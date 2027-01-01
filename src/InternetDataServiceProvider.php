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
    /** Every config key this provider reads; any other does nothing, and building the middleware warns of it. */
    private const OPTIONS = [
        'client', 'api_key', 'base_url', 'timeout', 'retries', 'ip_selector', 'block_condition', 'fail_closed',
        'on_missing_field', 'skip', 'on_warn', 'cache_store', 'allow_bots', 'on_error', 'on_blocked',
    ];

    /** How long the cache store holds a warning once said, as long as the core holds its own. */
    private const WARN_TTL_SECONDS = 3600;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/internetdata.php', 'internetdata');

        $this->app->singleton(InternetDataMiddleware::class, function ($app): InternetDataMiddleware {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('internetdata', []);
            $strays = array_diff(array_map('strval', array_keys($config)), self::OPTIONS);
            $onBlocked = $config['on_blocked'] ?? [InternetDataMiddleware::class, 'refuse'];
            unset($config['on_blocked']);
            $store = self::store($app, $config['cache_store'] ?? null);

            $middleware = new InternetDataMiddleware(
                new Core(self::options($config, $store), Selectors::default()),
                $onBlocked,
            );
            self::warnOfStrays($strays, $store, $config['on_warn'] ?? null);

            return $middleware;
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
            timeout: self::seconds($config['timeout'] ?? null),
            retries: isset($config['client']) ? null : self::attempts($config['retries'] ?? null),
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

    /**
     * The configured time limit in seconds. A blank one, which `env()` gives for a variable set to
     * nothing, is the default, and anything else that is no number is refused: cast as it stood, a
     * blank read as 0, which is no limit at all, and `500ms` as 500 seconds.
     */
    private static function seconds(mixed $timeout): float
    {
        if ($timeout === null || (is_string($timeout) && trim($timeout) === '')) {
            return 2.5;
        }
        if (!is_numeric($timeout)) {
            throw new \InvalidArgumentException('internetdata: timeout must be a number of seconds');
        }
        return (float) $timeout;
    }

    /** An empty environment variable uses the default. Reject words and fractions before casting. */
    private static function attempts(mixed $retries): ?int
    {
        if ($retries === null || (is_string($retries) && trim($retries) === '')) {
            return null;
        }
        if (is_string($retries) && preg_match('/\A\+?([0-9]+)(?:\.0+)?\z/', trim($retries), $digits)) {
            // Keep the range check exact even when the value is too large for a float.
            $retries = ltrim($digits[1], '0') ?: '0';
        }
        if (is_float($retries) && (float) (int) $retries === $retries) {
            $retries = (int) $retries;
        }
        if (is_int($retries) || is_string($retries)) {
            $count = filter_var($retries, FILTER_VALIDATE_INT);
            if ($count !== false) {
                return $count;
            }
        }
        throw new \InvalidArgumentException('internetdata: retries must be a whole number');
    }

    private static function store(Application $app, mixed $name): ?CacheInterface
    {
        if ($name === false || !$app->bound('cache')) {
            return null;
        }
        return $app['cache']->store(is_string($name) ? $name : null);
    }

    /**
     * One warning per key that names no option, never an exception: an app carrying one keeps booting.
     *
     * @param iterable<string> $strays
     */
    private static function warnOfStrays(iterable $strays, ?CacheInterface $store, mixed $onWarn): void
    {
        foreach ($strays as $key) {
            $nearest = self::nearest($key);
            $hint = $nearest === null
                ? 'The keys are ' . implode(', ', self::OPTIONS) . '.'
                : "Did you mean \"{$nearest}\"" . ($nearest === 'timeout' ? ', which takes seconds' : '') . '?';
            self::warnOnce(
                "unknown config key \"{$key}\" in config/internetdata.php, which does nothing. {$hint}",
                $store,
                $onWarn,
            );
        }
    }

    /** The option nearest `$key` by edit distance, or null where none is within a third of its length. */
    private static function nearest(string $key): ?string
    {
        $key = strtolower($key);
        $nearest = null;
        $distance = PHP_INT_MAX;
        foreach (self::OPTIONS as $option) {
            $d = levenshtein($key, $option);
            if ($d < $distance && $d <= strlen($key) / 3) {
                [$nearest, $distance] = [$option, $d];
            }
        }
        return $nearest;
    }

    /**
     * Says `$message` as the core's own warnings go, to `on_warn` or `error_log`: once an hour across
     * requests where the cache store holds it, since PHP-FPM builds the middleware per request.
     */
    private static function warnOnce(string $message, ?CacheInterface $store, mixed $onWarn): void
    {
        if ($store !== null) {
            try {
                $key = 'internetdata.warned.' . substr(hash('sha256', $message), 0, 40);
                if ($store->get($key) !== null) {
                    return;
                }
                $store->set($key, 1, self::WARN_TTL_SECONDS);
            } catch (\Throwable) {
                // A store that fails is no reason to fail the request or keep a message back.
            }
        }
        if (is_callable($onWarn)) {
            $onWarn($message);
            return;
        }
        error_log("[internetdata] {$message}");
    }
}
