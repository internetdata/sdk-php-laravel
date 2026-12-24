<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use InternetData\Client;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InternetData\Options;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A key the middleware does not read did nothing and said nothing: `block_conditon` left a VPN visitor with a
 * 200 where `block_condition` answers 403, and `allow_bot` sent no agent (2.0.5). Building the middleware warns
 * of each such key, naming the nearest, and never throws, so an app carrying one keeps booting.
 */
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

    public function testATypoedKeyIsWarnedOfOnceNamingItAndTheNearestKey(): void
    {
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);

        $this->build();

        self::assertCount(1, $this->warnings, 'one warning: ' . json_encode($this->warnings));
        self::assertStringContainsString('"block_conditon"', $this->warnings[0]);
        self::assertStringContainsString('Did you mean "block_condition"?', $this->warnings[0]);
    }

    public function testEveryStrayKeyIsWarnedOfOnceWithTheNearestKeyWhereOneIsNear(): void
    {
        $stray = [
            'block_conditon' => 'block_condition',
            'allow_bot' => 'allow_bots',
            'failclosed' => 'fail_closed',
            'timeout_ms' => 'timeout',
            'bogus' => null,
        ];
        foreach ($stray as $key => $nearest) {
            $this->app['config']->set("internetdata.{$key}", 1);
        }

        $this->build();

        self::assertCount(count($stray), $this->warnings, json_encode($this->warnings));
        foreach ($stray as $key => $nearest) {
            $named = array_values(array_filter(
                $this->warnings,
                static fn (string $message): bool => str_contains($message, "\"{$key}\""),
            ));
            self::assertCount(1, $named, "one warning names {$key}");
            if ($nearest === null) {
                self::assertStringNotContainsString('Did you mean', $named[0], 'nothing is near enough to suggest');
                continue;
            }
            self::assertStringContainsString("Did you mean \"{$nearest}\"", $named[0], $key);
        }
    }

    // `timeout_ms: 2500` read as `timeout: 2500` would hold a visitor for 42 minutes.
    public function testTheSuggestionForTimeoutSaysItIsInSeconds(): void
    {
        $this->app['config']->set('internetdata.timeout_ms', 2500);

        $this->build();

        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('seconds', $this->warnings[0]);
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
        self::assertEqualsCanonicalizing($read, $known, 'a key read and left out is warned of when set');
        self::assertSame([], array_values(array_diff($shipped, $known)), 'the shipped config names a key unread');
    }

    // A misconfiguration is the same on every request: saying so once is a warning, a million times an outage.
    public function testAStrayKeyIsWarnedOfAtBuildAndNeverAgainPerRequestOnceThereIsAStore(): void
    {
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);
        $this->app['config']->set('internetdata.cache_store', null);

        foreach ([1, 2, 3] as $request) {
            $this->app->forgetInstance(InternetDataMiddleware::class);
            $this->build();
        }

        self::assertCount(1, $this->warnings, 'PHP-FPM builds one per request; the store holds the warning');
    }

    public function testWithNoStoreEachBuildWarnsAgain(): void
    {
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);

        foreach ([1, 2] as $request) {
            $this->app->forgetInstance(InternetDataMiddleware::class);
            $this->build();
        }

        self::assertCount(2, $this->warnings);
    }

    public function testAStoreThatFailsHoldsNoWarningBackAndBreaksNothing(): void
    {
        $failing = new class (new ArrayStore()) extends Repository {
            public function get($key, $default = null): mixed
            {
                throw new \RuntimeException('the store is down');
            }
        };
        $this->app->instance('cache', new class ($failing) {
            public function __construct(private readonly Repository $store)
            {
            }

            public function store(?string $name = null): Repository
            {
                return $this->store;
            }
        });
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);
        $this->app['config']->set('internetdata.cache_store', null);

        $this->build();

        self::assertCount(1, $this->warnings);
    }

    public function testWithNoOnWarnTheWarningGoesToErrorLogAsTheCoresOthersDo(): void
    {
        $this->app['config']->set('internetdata.on_warn', null);
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);

        $this->build();

        $logged = (string) file_get_contents($this->errorLog);
        self::assertStringContainsString('[internetdata] ', $logged);
        self::assertStringContainsString('"block_conditon"', $logged);
        self::assertStringContainsString('"block_condition"', $logged);
        self::assertSame([], $this->warnings);
    }

    public function testAStrayKeyNeverStopsTheMiddlewareBuildingOrServing(): void
    {
        $this->app['config']->set('internetdata.block_conditon', ['isVpn' => true]);
        $this->app['config']->set('internetdata.allow_bot', true);

        $middleware = $this->build();
        $reached = false;
        $response = $middleware->handle(Request::create('/'), function () use (&$reached): Response {
            $reached = true;
            return new Response('served');
        });

        self::assertCount(2, $this->warnings, json_encode($this->warnings));
        self::assertTrue($reached);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('served', $response->getContent());
        self::assertCount(1, $this->stub->calls, 'the visitor was still looked up');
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
