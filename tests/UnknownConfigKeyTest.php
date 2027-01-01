<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Http\Request;
use InternetData\Client;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InternetData\Options;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class UnknownConfigKeyTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    /** @var list<string> What `on_warn` was handed. */
    private array $warnings = [];

    private Stub $stub;

    private string $errorLog = '';

    private string|false|null $errorLogWas = null;

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->stub = new Stub(Stub::lookups([
            self::PUBLIC_IP => ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP, ['is_vpn' => true])],
        ]));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('internetdata.client', new Client(
            new Options(cache: false, retries: 0, httpClient: $this->stub->client),
        ));
        $app['config']->set('internetdata.ip_selector', static fn (Request $r): string => self::PUBLIC_IP);
        $app['config']->set('internetdata.cache_store', false);
        $app['config']->set('internetdata.on_warn', function (string $message): void {
            $this->warnings[] = $message;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'internetdata-laravel-log-');
    }

    protected function tearDown(): void
    {
        if ($this->errorLogWas !== null) {
            ini_set('error_log', $this->errorLogWas === false ? '' : $this->errorLogWas);
        }
        @unlink($this->errorLog);
        parent::tearDown();
    }

    public function testAMisspelledBlockingRuleStopsTheMiddlewareBuilding(): void
    {
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);
        $this->app['config']->set('internetdata.cache_store', null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Did you mean "block_condition"?');
        $this->build();
    }

    public function testTheErrorNamesEveryUnknownKeyButNeverItsValue(): void
    {
        $stray = [
            'block_conditon' => 'block_condition',
            'allow_bot' => 'allow_bots',
            'failclosed' => 'fail_closed',
            'timeout_ms' => 'timeout',
            'bogus' => null,
        ];
        foreach ($stray as $key => $nearest) {
            $this->app['config']->set("internetdata.{$key}", 'example-private-value');
        }

        try {
            $this->build();
            self::fail('the middleware accepted unknown config keys');
        } catch (\InvalidArgumentException $error) {
            $message = $error->getMessage();
            self::assertStringNotContainsString('example-private-value', $message);
            foreach ($stray as $key => $nearest) {
                self::assertStringContainsString("unknown config key \"{$key}\"", $message);
                if ($nearest !== null) {
                    self::assertStringContainsString("Did you mean \"{$nearest}\"", $message);
                }
            }
            // Reading timeout_ms=2500 as timeout=2500 would hold a visitor for 42 minutes.
            self::assertStringContainsString('seconds', $message);
            self::assertSame([], $this->warnings);
            self::assertSame([], $this->stub->calls);
        }
    }

    public function testAKeyWithNoCloseMatchListsTheSupportedOptions(): void
    {
        $this->app['config']->set('internetdata.bogus', true);
        $this->app['config']->set('internetdata.on_warn', null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The keys are ');
        $this->build();
    }

    public function testACorrectlySpelledFullConfigWarnsOfNothing(): void
    {
        $full = [
            'client' => new Client(new Options(cache: false, retries: 0, httpClient: $this->stub->client)),
            'api_key' => 'k_full_set',
            'base_url' => 'http://127.0.0.1:9',
            'timeout' => 3,
            'retries' => 1,
            'ip_selector' => static fn (Request $r): string => self::PUBLIC_IP,
            'block_condition' => ['isVpn' => true],
            'fail_closed' => true,
            'on_missing_field' => 'ignore',
            'skip' => static fn (Request $r): bool => false,
            'on_warn' => function (string $message): void {
                $this->warnings[] = $message;
            },
            'cache_store' => false,
            'allow_bots' => true,
            'on_error' => static function (string $message): void {
            },
            'on_blocked' => static fn (Request $r, mixed $lookup): Response => new Response('no', 403),
        ];
        foreach ($full as $key => $value) {
            $this->app['config']->set("internetdata.{$key}", $value);
        }

        $this->build();

        self::assertSame([], $this->warnings);
        self::assertSame('', (string) file_get_contents($this->errorLog), 'nothing reached error_log either');
    }

    public function testTheShippedConfigAloneWarnsOfNothing(): void
    {
        // What the config reads from INTERNETDATA_API_KEY: with none, the middleware warns of it.
        $this->app['config']->set('internetdata.api_key', 'k');
        $this->app['config']->set('internetdata.on_warn', null);
        $this->app['config']->set('internetdata.client', null);
        $this->app['config']->set('internetdata.cache_store', null);

        $this->build();

        self::assertSame('', (string) file_get_contents($this->errorLog));
    }

    public function testTheKnownKeysAreExactlyTheOnesTheProviderReadsAndTheConfigShips(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../src/InternetDataServiceProvider.php');
        preg_match_all('/\$config\[\'(\w+)\'\]/', $source, $found);
        $read = array_values(array_unique($found[1]));
        $known = (new \ReflectionClass(InternetDataServiceProvider::class))->getConstant('OPTIONS');
        $shipped = array_keys(require __DIR__ . '/../config/internetdata.php');

        self::assertIsArray($known, 'the provider names the keys it reads');
        self::assertEqualsCanonicalizing($read, $known, 'a missing key would reject a valid option');
        self::assertSame([], array_values(array_diff($shipped, $known)), 'the shipped config names a key unread');
    }

    public function testACorrectlySpelledKeyStillBlocks(): void
    {
        $this->app['config']->set('internetdata.block_condition', ['isVpn' => true]);

        $response = $this->build()->handle(Request::create('/'), static fn (): Response => new Response('served'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->warnings);
    }

    private function build(): InternetDataMiddleware
    {
        // An error_log set in setUp is gone by the test body, so the capture starts here.
        $was = ini_set('error_log', $this->errorLog);
        $this->errorLogWas ??= $was;

        return $this->app->make(InternetDataMiddleware::class);
    }
}
