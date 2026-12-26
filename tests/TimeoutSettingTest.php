<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InternetData\Middleware\Options;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use ReflectionProperty;

/** What the `timeout` key reads as: `env()` gives a string, and an empty one for a blank variable. */
final class TimeoutSettingTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    public function testABlankTimeoutIsTheDefaultRatherThanNoLimit(): void
    {
        foreach (['', '  ', null] as $blank) {
            self::assertSame(2.5, $this->timeout($blank), var_export($blank, true));
        }
    }

    public function testANumberIsKeptAsGiven(): void
    {
        foreach ([[1.5, 1.5], ['1.5', 1.5], [3, 3.0], ['0', 0.0]] as [$given, $want]) {
            self::assertSame($want, $this->timeout($given), var_export($given, true));
        }
    }

    public function testTextThatIsNoNumberIsRefused(): void
    {
        foreach (['soon', '500ms', '2,5', false, true] as $wrong) {
            try {
                $this->timeout($wrong);
                self::fail(var_export($wrong, true) . ' was taken');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('timeout', $e->getMessage());
            }
        }
    }

    private function timeout(mixed $configured): float
    {
        $this->app['config']->set('internetdata.api_key', 'k');
        $this->app['config']->set('internetdata.timeout', $configured);
        $this->app->forgetInstance(InternetDataMiddleware::class);

        $middleware = $this->app->make(InternetDataMiddleware::class);
        $core = (new ReflectionProperty($middleware, 'core'))->getValue($middleware);
        /** @var Options $options */
        $options = (new ReflectionProperty($core, 'options'))->getValue($core);
        return $options->timeout;
    }
}
