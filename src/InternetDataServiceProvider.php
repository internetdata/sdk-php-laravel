<?php

declare(strict_types=1);

namespace InternetData\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InternetData\Middleware\Core;
use InternetData\Middleware\Options;
use Psr\SimpleCache\CacheInterface;

/**
 * Wires the middleware from `config/internetdata.php`.
 *
 * Auto-discovered, so `composer require internetdata/laravel` is enough; only the
 * middleware registration is yours to do.
 */
final class InternetDataServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/internetdata.php', 'internetdata');

        $this->app->singleton(InternetDataMiddleware::class, function ($app): InternetDataMiddleware {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('internetdata', []);
            $onBlocked = $config['on_blocked'] ?? [InternetDataMiddleware::class, 'refuse'];
            unset($config['on_blocked']);

            return new InternetDataMiddleware(
                new Core(self::options($config, self::store($app, $config['cache_store'] ?? null)), Selectors::default()),
                $onBlocked,
            );
        });
    }

    public function boot(): void
    {
        $this->publishes(
            [__DIR__ . '/../config/internetdata.php' => $this->app->configPath('internetdata.php')],
            'internetdata-config'
        );
    }

    /**
     * Config is snake_case, as Laravel config always is; the core's Options are
     * camelCase named arguments. This is the one place the two meet.
     *
     * @param array<string, mixed> $config
     */
    private static function options(array $config, ?CacheInterface $store): Options
    {
        return new Options(
            client: $config['client'] ?? null,
            apiKey: $config['api_key'] ?? null,
            baseUrl: $config['base_url'] ?? null,
            timeout: (float) ($config['timeout'] ?? 2.5),
            retries: (int) ($config['retries'] ?? 0),
            ipSelector: $config['ip_selector'] ?? null,
            blockCondition: $config['block_condition'] ?? null,
            failClosed: (bool) ($config['fail_closed'] ?? false),
            onMissingField: (string) ($config['on_missing_field'] ?? 'warn'),
            skip: $config['skip'] ?? null,
            onWarn: $config['on_warn'] ?? null,
            cacheStore: $store,
            allowBots: (bool) ($config['allow_bots'] ?? false),
            onError: $config['on_error'] ?? null,
        );
    }

    private static function store(Application $app, mixed $name): ?CacheInterface
    {
        if ($name === false || !$app->bound('cache')) {
            return null;
        }
        return $app['cache']->store(is_string($name) ? $name : null);
    }
}
