# [<img src="https://s3.internetdata.io/internetdata-public/brand/mark.svg" alt="InternetData" height="28"/>](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel) InternetData Laravel Middleware

[![Packagist](https://img.shields.io/packagist/v/internetdata/laravel.svg)](https://packagist.org/packages/internetdata/laravel)
[![license](https://img.shields.io/packagist/l/internetdata/laravel.svg)](LICENSE)

The official [Laravel](https://laravel.com) middleware for the [InternetData](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel) API.

It looks up the visitor behind each request, where they are, which network they come from and whether it's a VPN, a proxy, Tor or a hosting server, and hands the answer to your code. Blocking is opt-in.

## Getting Started

```bash
composer require internetdata/laravel
```

Requires PHP 8.3 or newer and Laravel 10, 11, 12 or 13.

**Start with a free API key**, no card needed: create one in the [console](https://app.internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel) and pass it in. A free key answers the basics on its organization's quota: the Tor, relay and anycast flags, the hostname, `location` to the country and `asn` without its `type`. Past the quota, each lookup is `quota_exceeded` until the quota resets. A paid plan answers more, the company and its abuse contact, the VPN and proxy flags, the city and the services among them, at the volume you need ([pricing](https://internetdata.io/pricing?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel)).

The service provider is auto-discovered. Publish the config and register the middleware:

```bash
php artisan vendor:publish --tag=internetdata-config
```

```php
// bootstrap/app.php (Laravel 11+)
->withMiddleware(function (Middleware $middleware) {
    $middleware->append(\InternetData\Laravel\InternetDataMiddleware::class);
})
```

Set `INTERNETDATA_API_KEY` in your `.env`.

```php
use InternetData\Laravel\InternetDataMiddleware;

Route::get("/", function (Request $request) {
    $result = InternetDataMiddleware::lookup($request)?->result;
    return "Hello, visitor from " . ($result?->location->countryName ?? "somewhere");
});
```

By default nothing is blocked. Every request gets an answer and your own code decides what it means: a currency to show, a sign-up to review, a page to keep from some countries.

## Blocking

Set a `block_condition` and a matching request is answered with `403` and never reaches your code.

```php
// config/internetdata.php
'block_condition' => ['location' => ['country' => ['CU', 'IR', 'KP']]],
```

A condition is written in the shape of a `Result`, and only the members you name are considered, so it can refuse on anything in the answer. The country works on every plan, and so does the first of these:

```php
['isAnycast' => true]                                     // anycast space
['isBot' => true]                                         // crawlers, monitors and scanners
['place' => ['category' => 'airport']]                    // an airport's network, on a paid plan that includes it
['isPlace' => true]                                       // any place's network, on a paid plan
[['isSatellite' => true], ['isCarrier' => true]]          // satellite and mobile carrier space
[['isVpn' => true], ['isTor' => true]]                    // anonymity: a list is OR
['isVpn' => true, 'vpn' => ['provider' => 'nordvpn']]     // one provider
['isDcproxy' => true, 'dcproxy' => ['hits' => ['gte' => 5]]]  // a numeric threshold
```

A rule on residential proxies or on hosting also refuses people on iCloud Private Relay, Apple's service for iPhone and Mac users, whose addresses are often seen as both. If you write one, let those visitors through first, as a handler can:

```php
Route::post('/signup', function (Request $request) {
    $result = InternetDataMiddleware::lookup($request)?->result;
    if (!$result?->isRelay && ($result?->isResproxy || $result?->isHosting)) {
        return response('Please sign up from your own connection.', 403);
    }
    // ...
});
```

Values are matched by equality, strings without regard to case. A LIST means any-of. A map of `gte`/`gt`/`lte`/`lt` compares numbers, and every bound you give must hold, so two of them are a range. A member the answer holds as a list, such as `web`'s rows or `pubproxy.protocols`, matches when any one element does, and a nested condition must hold within that one element. Members set to `false` or `null` are ignored, so a condition states the signals you act on; one that constrains nothing would match every request, and is refused when the middleware is built rather than silently blocking all your traffic.

A typo in `block_condition` can leave a route unprotected. When Laravel builds the middleware, it now throws `InvalidArgumentException` for any unknown top-level key in `config/internetdata.php`. The message lists each key and suggests a spelling when it finds a close match. Fix the file and run `php artisan config:cache` again if you cache your configuration.

Inside `block_condition`, a field the lookup can't find still follows [`on_missing_field`](#absent-is-not-false).

## Let a verified crawler through

Set `allow_bots` and the middleware sends each request's own `User-Agent` with its lookup when it names a crawler, so the answer says whose bot it names and whether this address bears that out. A request whose verdict is `verified`, a crawler its operator vouches for here, is never refused, whatever `block_condition` matches; its answer is still attached:

```php
'allow_bots' => true,
'block_condition' => ['isDcproxy' => true],
```

With it on, a condition can also refuse a forged crawler: `['userAgent' => ['verdict' => 'spoofed']]`. Any other agent, or none, is not sent, since its verdict could only be `not_bot`. One address is looked up with at most four crawler agents an hour, remembered in the app's cache store (`cache_store`) so the bound holds under PHP-FPM too (with it set to `false`, only within one process): past those its lookup sends none, and a request passes as a crawler only where the answer's `bot.verified` is true. Only an answer on a paid plan that includes it carries the verdict, and `bot` is a paid member too, so a key on a plan without it gets no bot pass and nothing is let through by it; the middleware warns, at most once an hour, when an agent was sent and the answer had no verdict. Off by default, since on, answers are cached per address and user agent rather than per address.

`$lookup->agentWithheld` is `true` where a crawler's agent was not sent: past those four, or because its name came after the 1,024 bytes an agent is cut to. No verdict comes back for such a request, so a condition on the verdict cannot match it. To refuse there a request from an address that is no verified bot's (`bot` is a paid member too, and on a plan without it this lets every request through), run this after `InternetDataMiddleware`:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use InternetData\Laravel\InternetDataMiddleware;

class RefuseUnverifiedCrawlers
{
    public function handle(Request $request, Closure $next): mixed
    {
        $lookup = InternetDataMiddleware::lookup($request);
        $bot = $lookup?->result?->bot;
        if ($lookup?->agentWithheld && $bot !== null && $bot->verified !== true) {
            return response()->json(['error' => 'access denied'], 403);
        }
        return $next($request);
    }
}
```

## Where the client address comes from

This is the setting that decides whether any of the above works, and it is the one thing only you can get right.

By default the middleware uses `$request->ip()`, which honours Laravel's own `TrustProxies` middleware. That is the right fix behind a load balancer: set `TrustProxies` to the proxies actually in front of you and `ip()` walks the chain for you. Without it, and behind one, every visitor looks like the load balancer, and that is the address that gets looked up: every visitor gets its country and network, and if it is a hosting address, a hosting rule blocks everyone. A load balancer in your own network usually has a private address, which the middleware answers locally without a lookup, as an address with no country, and logs a warning.

For an edge that writes the address into its own header, name the header:

```php
// config/internetdata.php
'ip_selector' => \InternetData\Laravel\Selectors::header('CF-Connecting-IP'),
```

That header is read from every connection, whatever your proxy settings, so name it only when your edge is the one way in: let only its published address ranges reach the app, or have your own proxy drop the header from every other connection. Otherwise a visitor who reaches the app directly picks the address that gets looked up.

`\InternetData\Laravel\Selectors::xff()` reads the leftmost address in `X-Forwarded-For`. A visitor can supply that address unless your proxy overwrites the header. With one proxy, use `Selectors::xff(1)` to read the address your proxy saw.

Set `depth` to the number of entries your trusted proxies add. To check, send a request through all your proxies without supplying `X-Forwarded-For` yourself. Count the addresses in the header your app receives. A positive `depth` counts from the right.

If the header is missing or shorter than `depth`, the middleware looks up `REMOTE_ADDR` and warns once. Set `depth` too high and your app may look up its own proxy for every visitor. A rule that blocks hosting networks could then block everyone. If the header has enough entries, an excessive `depth` can select an address the visitor supplied without any warning.

Anything else, name a static method of your own, `'ip_selector' => [App\Support\Visitor::class, 'address']`, declared `public static function address(Request $request): ?string`. A closure in the config file stops `php artisan config:cache`.

If the address resolves to a private one, the middleware says so, at most once an hour across requests through the cache store (`cache_store`; once per request with it set to `false`, which under PHP-FPM is every request). That is expected locally and is the signal to fix your configuration anywhere else.

## When a lookup fails

The request is let through, and the reason is on the answer's `error`. Our outage should not become yours, so a network failure, a rate limit or a rejected key all fail open. Set `fail_closed` to block instead. Private addresses are answered locally and never fail, so this will not lock you out in development.

Each is logged, at most once a minute across requests through the cache store (`cache_store`). A key the API refuses, `unauthorized` or `forbidden`, is logged at error level, to PHP's error log or `on_error`, since requests are not being checked until it is replaced. A network failure, a server error or a rate limit is a warning, to the error log or `on_warn`. A `bad_request` is not logged, since a visitor can cause one. Without an `api_key` or a `client`, lookups run on the small quota your server's own address has, with the basic fields alone, and the middleware warns of it when it is built.

When your organization runs out of lookups, the API returns `429` without `Retry-After`. The same happens when your server runs out of keyless lookups. The request goes through with no result and a `quota_exceeded` error unless you set `fail_closed` to refuse it.

The middleware reports `quota_exceeded` to `on_error` or PHP's error log. The cache store limits the message to once a minute across requests. If you set `cache_store` to `false`, the limit applies to each middleware instance. Under PHP-FPM that means once per request.

## Cost and latency

Answers are cached for an hour in your app's default cache store, keyed by a hash of your API key and the visitor's address, so a returning visitor costs nothing even under PHP-FPM, where the application is built afresh for every request. Private addresses never leave the process. A lookup is one request to our API, bounded at 2.5 seconds by default and not retried: on a request path, failing open quickly beats holding a visitor while we try again.

Name another store from `config/cache.php` with `cache_store`, or set it to `false` to keep answers in the client alone, which under PHP-FPM lasts one request.

Beyond a few million distinct visitors a day, stop calling the API per request: look addresses up locally in [our databases](https://internetdata.io/databases?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel) instead.

## Absent is not false

The free plan's answer leaves out `company` and `abuse`, `isVpn`, `isHosting`, `isCdn`, the five proxy flags, `isBot`, `isCarrier`, `isSatellite`, the service flags and `isPlace`, the detail behind them (`place` too), and the paid members inside `location` and `asn`, such as `location->city` and `asn->type`. A property your plan does not include is `null`, which means "not in your plan" rather than "checked, and no". That holds for the eight flags `isBot`, `isCarrier`, `isSatellite`, `isSsh`, `isSmtp`, `isWeb`, `isDnsResolver` and `isBittorrent`, for `asn->type`, and for `company` and `abuse` too: each reads `null` when the answer leaves it out, never `false`, `''` or an empty object, and a condition naming one is warned about.

```php
$lookup->result->isVpn ?? false   // when you only want the flag
$lookup->result->company?->name   // null on the free plan, never ''
```

A `block_condition` naming a member your plan does not serve, such as `location.city` or `asn.type` on the free plan, can never match, and neither can a misspelled limit such as `gtee` for `gte`, so the middleware warns, at most once an hour across requests through the cache store (`cache_store`; once per request with it set to `false`), instead of failing silently. A term inside `company` or `abuse` is reported by that object's name, `company`. Set `on_missing_field` to `throw` to make it an error.

## Upgrading from 2.x

Use PHP 8.3 or newer. This release requires [InternetData for PHP 4.0](https://github.com/internetdata/sdk-php#upgrading-from-3x). If you read options directly, change `$options->apiKey` to `$options->apiKey()` and `$options->baseUrl` to `$options->baseUrl()`. The SDK also uses methods for sign-in codes and tokens. This keeps those values out of framework dumps. Your own configuration and anything you log yourself can still show them.

The SDK returns `DateTimeImmutable` for dates such as `firstSeen` and `lastSeen` on service details, AS prefixes and DNS records. To get the date as text, use `$detail->firstSeen?->format('Y-m-d')`. If you create an `Asn` yourself, pass `country` and `rpkiStatus` before the optional `type`.

On a visitor lookup, replace `$result->hostedDomains` with `$result->reverseIp`. Handle a spent quota through `quota_exceeded`. The SDK no longer uses `capReached` or `CapReachedException`.

## Other Libraries

There are official InternetData client libraries available for many languages including PHP, Python, Go, Java, and Ruby. See our GitHub at https://github.com/internetdata for more.

## About InternetData

Geolocation, anonymity, ownership, network, service and domain data for any IP address, AS or domain, by API or as databases you download.

[<picture><source media="(prefers-color-scheme: dark)" srcset="https://s3.internetdata.io/internetdata-public/brand/logo-dark.svg"><img src="https://s3.internetdata.io/internetdata-public/brand/logo.svg" alt="InternetData" height="40"/></picture>](https://internetdata.io/?utm_source=readme&utm_medium=referral&utm_campaign=sdk-php-laravel)

## License

This project is licensed under the [MIT License](LICENSE).
