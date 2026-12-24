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

/**
 * The middleware as an app gets it: from the service provider, configured through
 * `config/internetdata.php`. Every other test builds the core by hand, so a key the
 * provider dropped on its way to the core would pass them all.
 */
final class ServiceProviderTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    private Stub $stub;

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->stub = new Stub(Stub::lookups([
            self::PUBLIC_IP => ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP)],
        ]));
        $app['config']->set('internetdata.client', new Client(
            new Options(cache: false, retries: 0, httpClient: $this->stub->client),
        ));
        $app['config']->set('internetdata.ip_selector', static fn (Request $r): string => self::PUBLIC_IP);
        $app['config']->set(
            'internetdata.block_condition',
            ['location' => ['country' => ['CU', 'IR', 'AT']]],
        );
    }

    // `on_error` is where a capped lookup's error goes, and the provider must carry it to the core: a
    // key it dropped would send the error to error_log instead.
    public function testOnErrorReachesTheCoreAndACappedLookupIsLoggedThere(): void
    {
        $stub = new Stub(Stub::lookups([
            self::PUBLIC_IP => ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP, ['cap_reached' => true])],
        ]));
        $logged = [];
        $this->app['config']->set('internetdata.client', new Client(
            new Options(cache: false, retries: 0, httpClient: $stub->client),
        ));
        $this->app['config']->set('internetdata.on_error', function (string $m) use (&$logged): void {
            $logged[] = $m;
        });

        $middleware = $this->app->make(InternetDataMiddleware::class);
        $response = $middleware->handle(Request::create('/'), static fn (): Response => new Response('ok'));

        self::assertSame(200, $response->getStatusCode(), 'a capped lookup fails open');
        self::assertCount(1, $logged);
        self::assertStringContainsString('quota_exceeded', $logged[0]);
    }

    public function testWithNoKeyBuildingTheMiddlewareWarnsOnce(): void
    {
        $noKey = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        )['middleware']['noKey'];
        $warnings = [];
        $this->app['config']->set('internetdata.client', null);
        $this->app['config']->set('internetdata.cache_store', false);
        $this->app['config']->set('internetdata.on_warn', function (string $m) use (&$warnings): void {
            $warnings[] = $m;
        });

        foreach ($noKey['keys'] as $key) {
            $warnings = [];
            $this->app['config']->set('internetdata.api_key', $key);
            $this->app->forgetInstance(InternetDataMiddleware::class);
            $this->app->make(InternetDataMiddleware::class);

            self::assertCount($noKey['warnings'], $warnings, var_export($key, true));
            self::assertStringContainsString($noKey['names'], $warnings[0]);
        }

        $warnings = [];
        $this->app['config']->set('internetdata.api_key', 'k');
        $this->app->forgetInstance(InternetDataMiddleware::class);
        $this->app->make(InternetDataMiddleware::class);
        self::assertSame([], $warnings);
    }

    public function testAnOnBlockedThatCannotBeCalledIsRefusedWhenBuilt(): void
    {
        $given = ['App\\Missing', 'App\\Missing::refuse', [Refusals::class, 'missing'], Refusals::class, false];
        foreach ($given as $onBlocked) {
            $this->app['config']->set('internetdata.on_blocked', $onBlocked);
            $this->app->forgetInstance(InternetDataMiddleware::class);
            try {
                $this->app->make(InternetDataMiddleware::class);
                self::fail(var_export($onBlocked, true) . ' was taken as on_blocked');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('on_blocked must be callable', $e->getMessage());
            }
        }
    }

    public function testEveryFormOfCallableOnBlockedAnswersTheRefusal(): void
    {
        $refusals = new Refusals();
        foreach ([
            $refusals,
            [$refusals, 'answer'],
            [Refusals::class, 'answerStatically'],
            Refusals::class . '::answerStatically',
        ] as $i => $onBlocked) {
            $this->app['config']->set('internetdata.on_blocked', $onBlocked);
            $this->app->forgetInstance(InternetDataMiddleware::class);
            $response = $this->app->make(InternetDataMiddleware::class)
                ->handle(Request::create('/'), static fn (): Response => new Response('ok'));

            self::assertSame(451, $response->getStatusCode(), "form {$i}");
        }
    }

    public function testAConfiguredConditionRefusesTheRequest(): void
    {
        $middleware = $this->app->make(InternetDataMiddleware::class);
        $reached = false;
        $response = $middleware->handle(Request::create('/'), function () use (&$reached): Response {
            $reached = true;
            return new Response('ok');
        });

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($reached, 'the route answered a blocked request');
        self::assertCount(1, $this->stub->calls);
    }
}

/** An `on_blocked` in each shape PHP can call. */
final class Refusals
{
    public function __invoke(): Response
    {
        return new Response('no', 451);
    }

    public function answer(): Response
    {
        return new Response('no', 451);
    }

    public static function answerStatically(): Response
    {
        return new Response('no', 451);
    }
}
