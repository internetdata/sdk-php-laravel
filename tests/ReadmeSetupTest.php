<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Http\Request;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The setup the README gives, end to end: the published config, the key in the
 * variable the README names, and a real HTTP server standing in for the API. Every
 * other test hands the provider a client it built, so a key lost between `.env`
 * and the request would pass them all.
 */
final class ReadmeSetupTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';
    private const KEY = 'k_readme_setup';

    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/internetdata-laravel-' . bin2hex(random_bytes(6));
        mkdir(self::$dir);
        file_put_contents(self::$dir . '/answer.json', json_encode(Stub::answer(self::PUBLIC_IP)));
        file_put_contents(self::$dir . '/wrong-base.json', json_encode(self::wrongBaseUrlCase()['body']));
        self::$port = random_int(20000, 60000);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fake-api.php'],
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
    }

    /** The variable the README tells an app to put its key in. */
    private static function readmeVariable(): string
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        self::assertSame(
            1,
            preg_match('/Set `([A-Z][A-Z0-9_]*)` in your `\.env`/', $readme, $m),
            'the README no longer names the variable that holds the key',
        );
        return $m[1];
    }

    private static function setVariable(?string $value): void
    {
        $name = self::readmeVariable();
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::setVariable(null);
    }

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // Only what a test needs on top of the README: where the API is.
        $app['config']->set('internetdata.base_url', 'http://127.0.0.1:' . self::$port);
        $app['config']->set('internetdata.cache_store', false);
    }

    /** @return array{status: int, body: array<string, string>} The shared case for a mistaken base URL. */
    private static function wrongBaseUrlCase(): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../testdata/testdata.json'), true);
        $cases = array_column($data['middleware']['failedLookups']['cases'], null, 'name');
        return $cases['wrong-base-url'];
    }

    public function testABaseUrlThatAnswers404IsSaidOnceAtErrorLevel(): void
    {
        $errors = [];
        $base = 'http://127.0.0.1:' . self::$port . '/wrong-base';
        $this->app['config']->set('internetdata.api_key', self::KEY);
        $this->app['config']->set('internetdata.base_url', $base);
        $this->app['config']->set('internetdata.on_error', function (string $line) use (&$errors): void {
            $errors[] = $line;
        });

        $asked = $this->visit();
        $this->visit();

        self::assertSame('/wrong-base/' . self::PUBLIC_IP, $asked[0]['path']);
        self::assertCount(1, $errors);
        foreach (['bad_request', '404', 'base URL'] as $named) {
            self::assertStringContainsString($named, $errors[0]);
        }
        foreach (['wrong-base', '127.0.0.1', self::PUBLIC_IP, 'not found', self::KEY] as $kept) {
            self::assertStringNotContainsString($kept, $errors[0]);
        }
    }

    /** @return list<array{path: string, authorization: ?string}> */
    private function visit(): array
    {
        @unlink(self::$dir . '/requests.jsonl');
        $middleware = $this->app->make(InternetDataMiddleware::class);
        $reached = false;
        // A public visitor: a private address is answered without asking the API.
        $request = Request::create('/', server: ['REMOTE_ADDR' => self::PUBLIC_IP]);
        $response = $middleware->handle($request, function () use (&$reached): Response {
            $reached = true;
            return new Response('ok');
        });
        self::assertTrue($reached, 'the route never answered');
        self::assertSame(200, $response->getStatusCode());
        $log = (string) @file_get_contents(self::$dir . '/requests.jsonl');
        return array_map(
            static fn (string $line): array => json_decode($line, true),
            array_values(array_filter(explode("\n", $log))),
        );
    }

    public function testTheKeyFromTheReadmesVariableReachesTheApi(): void
    {
        self::setVariable(self::KEY);
        $this->refreshApplication();

        self::assertSame(
            [['path' => '/' . self::PUBLIC_IP, 'authorization' => 'Bearer ' . self::KEY]],
            $this->visit(),
        );
    }

    public function testWithoutTheVariableTheLookupIsKeyless(): void
    {
        self::setVariable(null);
        $this->refreshApplication();

        self::assertSame(
            [['path' => '/' . self::PUBLIC_IP, 'authorization' => null]],
            $this->visit(),
        );
    }
}
