<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use InternetData\Client;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InternetData\Laravel\Selectors;
use InternetData\Options;
use Orchestra\Testbench\TestCase;

/**
 * A client address that is not public means the middleware reads the wrong one. It is said once,
 * whatever the address: a visitor writing into the header the selector reads can name a new one on
 * every request, and PHP-FPM builds the middleware for each, so the app's cache store holds it.
 * The corpus's `bogonWarning` case, through the app's HTTP kernel, read off PHP's error log.
 */
final class BogonWarningTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    private Stub $stub;

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    protected function defineRoutes($router): void
    {
        $router->get('/', static fn (): string => 'ok')->middleware(InternetDataMiddleware::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->stub = new Stub(Stub::lookups([
            self::PUBLIC_IP => ['status' => 200, 'body' => Stub::answer(self::PUBLIC_IP)],
        ]));
        $this->app['config']->set('cache.default', 'array');
        $this->app['config']->set('internetdata.client', new Client(new Options(
            retries: 0,
            cacheStore: $this->app['cache']->store(),
            httpClient: $this->stub->client,
        )));
        $this->app['config']->set('internetdata.ip_selector', Selectors::header('X-Client-IP'));
        $this->app['config']->set('internetdata.block_condition', ['isHosting' => true]);
    }

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        return $data['middleware']['bogonWarning'];
    }

    /** One request as PHP-FPM serves it, with a middleware built for it. */
    private function visit(string $ip): void
    {
        $this->app->forgetInstance(InternetDataMiddleware::class);
        $this->get('/', ['X-Client-IP' => $ip])->assertOk();
    }

    /**
     * What the middleware writes to PHP's error log while `$run` runs. Pointed at a file from the test's
     * own body, since PHPUnit moves the log for each test after `setUp`.
     *
     * @param callable(): void $run
     * @return list<string>
     */
    private function logged(callable $run): array
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'internetdata-laravel-log-');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return array_values(array_filter(
                explode("\n", (string) file_get_contents($log)),
                static fn (string $line): bool => str_contains($line, '[internetdata]'),
            ));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    public function testEveryNonPublicAddressIsOneWarningAndAWarningOfAnotherKindStillComesOut(): void
    {
        $case = self::corpus();
        $lines = $this->logged(function () use ($case): void {
            foreach ($case['ips'] as $ip) {
                $this->visit($ip);
            }
            self::assertSame([], $this->stub->calls);
            $this->visit(self::PUBLIC_IP);
            $this->visit(self::PUBLIC_IP);
        });
        self::assertCount($case['warnings'] + 1, $lines, $case['why']);
        self::assertStringContainsString('not a public address', $lines[0]);
        self::assertStringContainsString('isHosting', $lines[$case['warnings']]);
    }

    public function testAZonedAddressIsNamedWithoutItsZone(): void
    {
        $zoned = self::corpus()['zoned'];
        $lines = $this->logged(function () use ($zoned): void {
            $this->visit($zoned['ip']);
        });
        self::assertCount(1, $lines);
        self::assertStringContainsString("as {$zoned['names']}, which is not a public address", $lines[0]);
        self::assertStringNotContainsString('%', $lines[0]);
        self::assertStringNotContainsString("\x1b", $lines[0]);
        self::assertStringNotContainsString('forged', $lines[0]);
        self::assertSame([], $this->stub->calls);
    }
}
