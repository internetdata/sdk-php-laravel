<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Http\Request;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * PHP-FPM, mod_php and the built-in server build the application afresh for every request, and the
 * middleware's core with it, so a bound the core keeps itself is a bound of one request: six requests
 * against a spent quota wrote six error lines, and every request the same warning. Each request here is
 * a fresh application over one cache on disk, as the provider wires it by default, served by a real
 * origin answering `429`, and what PHP's error log holds afterwards is counted.
 */
final class SpentQuotaTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';
    private const PRIVATE_IP = '10.0.0.7';
    /** What the core writes to PHP's error log for a spent quota. */
    private const QUOTA_LINE = '[internetdata] error: a lookup failed with quota_exceeded';

    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $dir = '';

    /** The `cache_store` the provider reads: null is the app's default store. */
    private string|false|null $cacheStore = null;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/internetdata-laravel-quota-' . bin2hex(random_bytes(6));
        mkdir(self::$dir);
        self::$port = random_int(20000, 60000);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/spent-quota-api.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_API_DIR' => self::$dir],
        );
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', self::$port);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        self::fail('the stand-in API never listened');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::remove(self::$dir);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    }

    protected function setUp(): void
    {
        // A cache of this test's own, before the first application is built over it.
        self::remove(self::$dir . '/cache');
        @unlink(self::$dir . '/requests.jsonl');
        $this->cacheStore = null;
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'file');
        $app['config']->set('cache.stores.file.path', self::$dir . '/cache');
        $app['config']->set('internetdata.api_key', 'k');
        $app['config']->set('internetdata.base_url', 'http://127.0.0.1:' . self::$port);
        if ($this->cacheStore !== null) {
            $app['config']->set('internetdata.cache_store', $this->cacheStore);
        }
    }

    /**
     * One request, as PHP-FPM serves it: the application, the provider's singleton and its core built afresh.
     *
     * @param callable(): void $run The requests, with PHP's error log pointed at a file of its own
     * @return string What PHP's error log holds afterwards
     */
    private function errorLog(callable $run): string
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'internetdata-laravel-errors');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return (string) file_get_contents($log);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    private function visit(string $peer): void
    {
        $this->refreshApplication();
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => $peer]);
        $response = $this->app->make(InternetDataMiddleware::class)
            ->handle($request, static fn (): Response => new Response('ok'));
        self::assertSame(200, $response->getStatusCode(), 'a spent quota fails open');
    }

    private static function lookups(): int
    {
        return count(array_filter(explode("\n", (string) @file_get_contents(self::$dir . '/requests.jsonl'))));
    }

    public function testASpentQuotaIsLoggedOnceAcrossRequestsThroughTheDefaultStore(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PUBLIC_IP);
            }
        });

        self::assertSame(3, self::lookups(), 'every request asked the API');
        self::assertSame(1, substr_count($log, self::QUOTA_LINE), 'three requests, one line in PHP\'s error log');
    }

    public function testWithoutAStoreEachRequestLogsASpentQuota(): void
    {
        $this->cacheStore = false;
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PUBLIC_IP);
            }
        });

        self::assertSame(3, substr_count($log, self::QUOTA_LINE), 'a bound kept per request holds nothing between them');
    }

    public function testAWarningIsGivenOnceAcrossRequestsThroughTheDefaultStore(): void
    {
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PRIVATE_IP);
            }
        });

        self::assertSame(0, self::lookups(), 'a private address is answered locally');
        self::assertSame(1, substr_count($log, 'not a public address'));
    }

    public function testWithoutAStoreEachRequestGivesTheWarning(): void
    {
        $this->cacheStore = false;
        $log = $this->errorLog(function (): void {
            foreach ([1, 2, 3] as $_) {
                $this->visit(self::PRIVATE_IP);
            }
        });

        self::assertSame(3, substr_count($log, 'not a public address'), 'a warning kept per request is given every request');
    }
}
