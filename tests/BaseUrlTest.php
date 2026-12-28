<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;

/**
 * A `base_url` no request can be sent to fails the request that needs the middleware, rather than
 * letting every visitor through without a lookup.
 */
final class BaseUrlTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    public function testABaseUrlNoRequestCanBeSentToFailsTheRequest(): void
    {
        foreach (['https://gateway.example.test:99999', 'api.internetdata.io', '', 'https://127.0.0.1.'] as $baseUrl) {
            $this->app['config']->set('internetdata.base_url', $baseUrl);
            $this->app['config']->set('internetdata.api_key', 'k');
            $this->app['config']->set('internetdata.cache_store', false);
            $this->app['config']->set('internetdata.block_condition', ['isVpn' => true]);
            $this->app->forgetInstance(InternetDataMiddleware::class);
            $reached = false;
            Route::get('/guarded', static function () use (&$reached): string {
                $reached = true;
                return 'reached';
            })->middleware(InternetDataMiddleware::class);

            $response = $this->app->make(Kernel::class)->handle(
                Request::create('/guarded', server: ['REMOTE_ADDR' => '146.70.116.130']),
            );

            self::assertFalse($reached, var_export($baseUrl, true) . ' let the visitor through');
            self::assertSame(500, $response->getStatusCode(), var_export($baseUrl, true));
            self::assertInstanceOf(InvalidArgumentException::class, $response->exception);
            self::assertSame('baseUrl is not an http or https URL with a host', $response->exception->getMessage());
        }
    }
}
