<?php

declare(strict_types=1);

namespace InternetData\Laravel;

use Illuminate\Http\Request;

/**
 * A selector that `php artisan config:cache` can write into the cached config and read back,
 * which it cannot do with a closure. Built by `Selectors::header()` and `Selectors::xff()`.
 *
 * @internal
 */
final class CacheableSelector
{
    public function __construct(
        private readonly string $method,
        private readonly string|int $argument,
    ) {
    }

    public function __invoke(Request $request): ?string
    {
        return (Selectors::bound()->{$this->method}($this->argument))($request);
    }

    /** @param array{method: string, argument: string|int} $properties */
    public static function __set_state(array $properties): self
    {
        return new self($properties['method'], $properties['argument']);
    }
}
