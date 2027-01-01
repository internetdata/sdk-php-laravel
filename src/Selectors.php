<?php

declare(strict_types=1);

namespace InternetData\Laravel;

use Illuminate\Http\Request;
use InternetData\Middleware\RequestView;
use InternetData\Middleware\Selectors as CoreSelectors;

/**
 * The client-address selectors, bound to a Laravel request.
 *
 * There is no portable default, so this is yours to choose - but Laravel already has
 * an answer for the common case, and it is the one to reach for first.
 */
final class Selectors
{
    private static ?CoreSelectors $bound = null;

    /** @internal The core's selectors over a Laravel request. */
    public static function bound(): CoreSelectors
    {
        return self::$bound ??= new CoreSelectors(
            static fn (Request $request): RequestView => new RequestView(
                header: static fn (string $name): ?string => self::joined($request, $name),
                frameworkIp: static fn (): ?string => $request->ip(),
                connectionIp: static fn (): ?string => $request->server->get('REMOTE_ADDR'),
            )
        );
    }

    /**
     * A header's every line as one list, joined with `, ` (RFC 9110 section 5.3), where
     * `HeaderBag::get()` returns the first line alone: a runtime that hands the framework
     * each line of a repeated `X-Forwarded-For` as its own value would otherwise count hops
     * from the caller's line.
     */
    private static function joined(Request $request, string $name): ?string
    {
        $lines = array_filter($request->headers->all($name), static fn (?string $line): bool => $line !== null);
        return $lines === [] ? null : implode(', ', $lines);
    }

    /**
     * `$request->ip()`, which honours Laravel's own TrustProxies middleware.
     *
     * That is the right fix behind a load balancer: set `TrustProxies` to the proxies
     * actually in front of you and `ip()` walks the chain for you. Without it, and
     * behind one, every visitor looks like the load balancer: its country, its
     * network, and a hosting address a hosting rule would block them all for.
     */
    public static function default(): callable
    {
        return self::bound()->default();
    }

    /**
     * An address from `X-Forwarded-For`, ignoring TrustProxies.
     *
     * A visitor can supply the leftmost entry (depth 0). A positive depth counts
     * from the right. When the header is missing or too short, the middleware
     * uses the connection's REMOTE_ADDR and warns once.
     */
    public static function xff(int $depth = 0): callable
    {
        return new CacheableSelector('xff', $depth);
    }

    /**
     * An address from a single-value header your edge writes -
     * `Selectors::header('CF-Connecting-IP')` behind Cloudflare. Falls back to
     * `$request->ip()` when the header is absent.
     */
    public static function header(string $name): callable
    {
        return new CacheableSelector('header', $name);
    }
}
