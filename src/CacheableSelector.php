<?php

declare(strict_types=1);

namespace InternetData\Laravel;

use InternetData\Middleware\WarningSelector;

/**
 * A selector that `php artisan config:cache` can write into the cached config and read back,
 * which it cannot do with a closure. Built by `Selectors::header()` and `Selectors::xff()`.
 *
 * @internal
 */
final class CacheableSelector implements WarningSelector
{
    public function __construct(
        private readonly string $method,
        private readonly string|int $argument,
    ) {
    }

    public function __invoke(mixed $request, ?callable $warn = null): ?string
    {
        $selector = Selectors::bound()->{$this->method}($this->argument);
        return $selector instanceof WarningSelector ? $selector($request, $warn) : $selector($request);
    }

    /** @param array{method: string, argument: string|int} $properties */
    public static function __set_state(array $properties): self
    {
        return new self($properties['method'], $properties['argument']);
    }
}
