<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InternetData\Client;
use InternetData\ErrorKind;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\Selectors;
use InternetData\Middleware\Core;
use InternetData\Middleware\Lookup;
use InternetData\Middleware\Options as MwOptions;
use InternetData\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

/**
 * The middleware, driven with real Laravel requests, plus the shared corpus.
 *
 * A request from 127.0.0.1 is a bogon and is answered locally without a request.
 * Anything that needs a served answer therefore has to arrive wearing a public
 * address, through a selector.
 */
final class MiddlewareTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    /** @return array<string, mixed> */
    private static function corpus(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        return $data['middleware'];
    }

    private static function toIdiom(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'toIdiom'], $value);
        }
        $out = [];
        foreach ($value as $key => $entry) {
            $out[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = self::toIdiom($entry);
        }
        return $out;
    }

    /** @param object|array<string, mixed> $body */
    private static function serving(object|array $body, int $status = 200): Stub
    {
        $ip = is_object($body) ? $body->ip : ($body['ip'] ?? self::PUBLIC_IP);
        return new Stub(Stub::lookups([$ip => ['status' => $status, 'body' => $body]]));
    }

    private static function client(Stub $stub): Client
    {
        return new Client(new Options(cache: false, retries: 0, httpClient: $stub->client));
    }

    private static function request(array $headers = [], string $ip = '127.0.0.1'): Request
    {
        $server = ['REMOTE_ADDR' => $ip];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return Request::create('/', 'GET', server: $server);
    }

    private static function middleware(MwOptions $options, mixed $onBlocked = null): InternetDataMiddleware
    {
        return new InternetDataMiddleware(
            new Core($options, Selectors::default()),
            $onBlocked ?? [InternetDataMiddleware::class, 'refuse'],
        );
    }

    private static function pass(InternetDataMiddleware $middleware, Request $request): Response
    {
        return $middleware->handle($request, static fn (Request $r): Response => new Response('ok'));
    }

    public function testVarDumperHidesTheApiKeyAndCredentialsInTheBaseUrl(): void
    {
        $options = new MwOptions(
            apiKey: 'example-key',
            baseUrl: 'https://example-login:example-password@example.test',
        );
        $middleware = self::middleware($options);
        $dumper = new CliDumper();
        $dumper->setColors(false);
        $dump = $dumper->dump((new VarCloner())->cloneVar([$options, $middleware]), true);

        self::assertStringContainsString('InternetDataMiddleware', $dump);
        self::assertStringContainsString('Options', $dump);
        self::assertStringNotContainsString('example-key', $dump);
        self::assertStringNotContainsString('example-login', $dump);
        self::assertStringNotContainsString('example-password', $dump);
        self::assertSame('example-key', $options->apiKey());
        self::assertSame('https://example-login:example-password@example.test', $options->baseUrl());
    }

    public function testEnrichesTheRequestAndLeavesTheDecisionToTheApp(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
        ));
        $request = self::request();
        $response = self::pass($middleware, $request);

        self::assertSame(200, $response->getStatusCode());
        $lookup = InternetDataMiddleware::lookup($request);
        self::assertInstanceOf(Lookup::class, $lookup);
        self::assertSame('AT', $lookup->result?->location->country);
        self::assertSame(9009, $lookup->result?->asn->asn);
        self::assertSame(self::PUBLIC_IP, $lookup->ip);
    }

    public function testBlocksWhenTheConditionMatchesAndTheRouteNeverRuns(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => ['CU', 'IR', 'AT']]],
        ));
        $reached = false;
        $response = $middleware->handle(self::request(), function (Request $r) use (&$reached): Response {
            $reached = true;
            return new Response('ok');
        });
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($reached, 'the route answered a blocked request');
    }

    public function testOnBlockedReplacesTheRefusal(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $middleware = self::middleware(
            new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                blockCondition: ['location' => ['country' => 'AT']],
            ),
            fn (Request $r, Lookup $l): Response => new JsonResponse(
                ['why' => $l->result->location->country],
                451
            ),
        );
        $response = self::pass($middleware, self::request());
        self::assertSame(451, $response->getStatusCode());
        self::assertSame('{"why":"AT"}', $response->getContent());
    }

    // The network's type is a paid answer's, so the condition is judged on an answer that serves it.
    public function testAConditionReachesAnyMemberOfTheAnswer(): void
    {
        $paid = Stub::answer(self::PUBLIC_IP, ['asn' => [...Stub::answer(self::PUBLIC_IP)['asn'], 'type' => 'hosting']]);
        $mismatch = self::middleware(new MwOptions(
            client: self::client(self::serving($paid)),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['asn' => ['type' => 'isp']],
        ));
        self::assertSame(200, self::pass($mismatch, self::request())->getStatusCode());

        $match = self::middleware(new MwOptions(
            client: self::client(self::serving($paid)),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['asn' => ['type' => 'HOSTING']],
        ));
        self::assertSame(403, self::pass($match, self::request())->getStatusCode());
    }

    // The free plan's answer leaves the network's type out, so a condition on it never matches there
    // and is warned about by its path.
    public function testANetworkTypeConditionOnAnAnswerWithoutItNeverMatches(): void
    {
        $warnings = [];
        $middleware = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['asn' => ['type' => 'hosting']],
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        $request = self::request();
        self::assertSame(200, self::pass($middleware, $request)->getStatusCode());
        self::assertNull(InternetDataMiddleware::lookup($request)?->result->asn->type);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('asn.type', $warnings[0]);
    }

    // The free plan's answer leaves out `company` and `abuse`, which read null: a condition
    // inside either never matches there and is warned about by the object's name, and the same
    // condition refuses an address whose paid answer carries the company.
    public function testACompanyConditionOnAnAnswerWithoutItNeverMatches(): void
    {
        $condition = ['company' => ['type' => 'hosting']];
        $warnings = [];
        $middleware = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: $condition,
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        $request = self::request();
        self::assertSame(200, self::pass($middleware, $request)->getStatusCode());
        $result = InternetDataMiddleware::lookup($request)?->result;
        self::assertNull($result?->company);
        self::assertNull($result->abuse);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('blockCondition names company,', $warnings[0]);

        $paid = Stub::answer(self::PUBLIC_IP, [
            'company' => ['name' => 'M247 LTD Vienna Infrastructure', 'domain' => 'm247.ro', 'type' => 'hosting'],
        ]);
        $warnings = [];
        $blocking = self::middleware(new MwOptions(
            client: self::client(self::serving($paid)),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: $condition,
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        self::assertSame(403, self::pass($blocking, self::request())->getStatusCode());
        self::assertSame([], $warnings);
    }

    // A bot is a paid answer's, so the condition is judged on an answer that serves `is_bot`,
    // from a public visitor read through the framework's own accessor.
    public function testABotConditionRefusesABotsAddressAndLetsAnotherThrough(): void
    {
        $bot = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer('66.249.66.1', ['is_bot' => true]))),
            blockCondition: ['isBot' => true],
        ));
        self::assertSame(403, self::pass($bot, self::request(ip: '66.249.66.1'))->getStatusCode());

        $person = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP, ['is_bot' => false]))),
            blockCondition: ['isBot' => true],
        ));
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertSame(200, self::pass($person, $request)->getStatusCode());
        self::assertFalse(InternetDataMiddleware::lookup($request)?->result->isBot);

        $free = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
            blockCondition: ['isBot' => true],
            onWarn: static function (string $m): void {
            },
        ));
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertSame(200, self::pass($free, $request)->getStatusCode());
        self::assertNull(InternetDataMiddleware::lookup($request)?->result->isBot, 'left out reads null, never false');
    }

    // IP Place is a paid answer's: `isPlace` and `place.category` refuse a place's address from a public
    // visitor, whether its point is served or null, another category and an empty row let through, and an
    // answer without the members reads null and is warned about.
    public function testAPlaceConditionRefusesAPlacesAddressAndLetsAnotherThrough(): void
    {
        $airport = ['category' => 'airport', 'name' => 'Heathrow Airport', 'city' => 'West Drayton', 'country' => 'GB',
            'iata' => 'LHR', 'confidence' => 'high'];
        $answers = [
            'a point' => [...$airport, 'latitude' => 51.4775, 'longitude' => -0.46139],
            'a null point' => [...$airport, 'latitude' => null, 'longitude' => null],
        ];
        foreach ($answers as $why => $place) {
            foreach ([['isPlace' => true], ['place' => ['category' => 'airport']]] as $condition) {
                $blocked = self::middleware(new MwOptions(
                    client: self::client(self::serving(Stub::answer('37.218.227.5', ['is_place' => true, 'place' => $place]))),
                    blockCondition: $condition,
                ));
                self::assertSame(
                    403,
                    self::pass($blocked, self::request(ip: '37.218.227.5'))->getStatusCode(),
                    $why . ' ' . json_encode($condition),
                );
            }
        }

        $hotel = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer('37.218.227.5', ['is_place' => true, 'place' => $airport]))),
            blockCondition: ['place' => ['category' => 'hotel']],
        ));
        self::assertSame(200, self::pass($hotel, self::request(ip: '37.218.227.5'))->getStatusCode());

        $person = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP, ['is_place' => false, 'place' => new \stdClass()]))),
            blockCondition: ['isPlace' => true],
        ));
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertSame(200, self::pass($person, $request)->getStatusCode());
        self::assertFalse(InternetDataMiddleware::lookup($request)?->result->isPlace);
        self::assertTrue(InternetDataMiddleware::lookup($request)?->result->place?->isEmpty());

        $warnings = [];
        $free = self::middleware(new MwOptions(
            client: self::client(self::serving(Stub::answer(self::PUBLIC_IP))),
            blockCondition: ['isPlace' => true],
            onWarn: function (string $m) use (&$warnings): void {
                $warnings[] = $m;
            },
        ));
        $request = self::request(ip: self::PUBLIC_IP);
        self::assertSame(200, self::pass($free, $request)->getStatusCode());
        self::assertNull(InternetDataMiddleware::lookup($request)?->result->isPlace, 'left out reads null, never false');
        self::assertCount(1, $warnings);
        self::assertStringContainsString('isPlace', $warnings[0]);
    }

    public function testTheRetiredCapFlagDoesNotPreventBlocking(): void
    {
        $body = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            false,
            512,
            JSON_THROW_ON_ERROR
        )->middleware->capped->body;
        self::assertTrue($body->cap_reached);
        $stub = self::serving($body);
        $logged = [];
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            blockCondition: ['location' => ['country' => 'AT']],
            onError: static function (string $message) use (&$logged): void {
                $logged[] = $message;
            },
        ));
        $request = self::request(ip: $body->ip);

        self::assertSame(403, self::pass($middleware, $request)->getStatusCode());
        self::assertSame(["/{$body->ip}"], $stub->calls);
        $lookup = InternetDataMiddleware::lookup($request);
        self::assertSame($body->ip, $lookup?->result?->ip);
        self::assertFalse(property_exists($lookup->result, 'capReached'));
        self::assertNull($lookup->error);
        self::assertSame([], $logged);
    }

    /**
     * The corpus's `quotaSpent` case, through the middleware: a key past its quota is refused with a `429`
     * and no answer, so the request goes on with nothing attached (or is refused under failClosed), and
     * one error naming quota_exceeded is logged a minute however many requests fail open.
     */
    public function testASpentQuotaFailsOpenAttachesNothingAndLogsOnceAMinute(): void
    {
        $spent = self::corpus()['quotaSpent'];
        self::assertSame(
            [429, [], ['level' => 'error', 'names' => 'quota_exceeded', 'atMostPerSeconds' => 60]],
            [$spent['status'], $spent['headers'], $spent['expect']['log']],
            'the corpus says what this test asserts',
        );
        $logged = [];
        $options = static function (bool $closed) use ($spent, &$logged): MwOptions {
            $stub = new Stub(Stub::lookups([self::PUBLIC_IP => [
                'status' => $spent['status'], 'headers' => $spent['headers'], 'body' => $spent['body'],
            ]]));
            return new MwOptions(
                client: new Client(new Options(cache: false, retries: 3, httpClient: $stub->client)),
                ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                blockCondition: self::toIdiom($spent['condition']),
                failClosed: $closed,
                onError: function (string $m) use (&$logged): void {
                    $logged[] = $m;
                },
            );
        };

        $open = self::middleware($options(false));
        for ($i = 0; $i < 4; $i++) {
            $request = self::request();
            self::assertSame(200, self::pass($open, $request)->getStatusCode(), 'fails open');
            $lookup = InternetDataMiddleware::lookup($request);
            self::assertNull($lookup?->result, 'nothing is attached');
            self::assertSame(ErrorKind::QuotaExceeded, $lookup?->error?->kind);
        }
        self::assertCount(1, $logged, 'one error a minute');
        self::assertStringContainsString('quota_exceeded', $logged[0]);

        $closed = self::middleware($options(true));
        self::assertSame(403, self::pass($closed, self::request())->getStatusCode(), 'failClosed refuses');
    }

    public function testSkipLeavesTheRequestUntouched(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => 'AT']],
            skip: fn (Request $r): bool => $r->path() === '/',
        ));
        $request = self::request();
        self::assertSame(200, self::pass($middleware, $request)->getStatusCode());
        self::assertNull(InternetDataMiddleware::lookup($request));
        self::assertSame([], $stub->calls);

        // Another path is looked up and refused, so the skip is what let the first one pass.
        $other = Request::create('/account');
        self::assertSame(403, self::pass($middleware, $other)->getStatusCode());
        self::assertCount(1, $stub->calls);
    }

    public function testAFailingLookupLetsTheVisitorThrough(): void
    {
        $failing = self::client(self::serving(['ip' => self::PUBLIC_IP, 'error' => 'boom'], 500));
        $middleware = self::middleware(new MwOptions(
            client: $failing,
            ipSelector: fn (Request $r): string => self::PUBLIC_IP,
            blockCondition: ['location' => ['country' => 'AT']],
        ));
        $request = self::request();
        self::assertSame(200, self::pass($middleware, $request)->getStatusCode());
        self::assertNotNull(InternetDataMiddleware::lookup($request)?->error);
    }

    // The test that matters. Every other assertion here would pass whether or not the
    // selector is right, because a direct connection has nothing to confuse.
    public function testAForgedXForwardedForIsIgnoredByDefault(): void
    {
        $stub = self::serving(Stub::answer(self::PUBLIC_IP));
        $middleware = self::middleware(new MwOptions(client: self::client($stub)));
        $request = self::request(['X-Forwarded-For' => self::PUBLIC_IP]);
        self::pass($middleware, $request);

        self::assertSame('127.0.0.1', InternetDataMiddleware::lookup($request)?->ip);
        self::assertSame([], $stub->calls, 'a bogon is answered locally, so nothing was asked');

        $explicit = self::serving(Stub::answer(self::PUBLIC_IP));
        $viaSelector = self::middleware(new MwOptions(
            client: self::client($explicit),
            ipSelector: Selectors::xff(),
        ));
        $forged = self::request(['X-Forwarded-For' => self::PUBLIC_IP]);
        self::pass($viaSelector, $forged);
        self::assertSame(self::PUBLIC_IP, InternetDataMiddleware::lookup($forged)?->ip);
    }

    /** @return array<string, array{string, string}> */
    public static function writtenWithAPort(): array
    {
        return [
            'IPv4' => ['45.83.91.1:51234', '45.83.91.1'],
            'IPv6' => ['[2001:4860:4860::8888]:443', '2001:4860:4860::8888'],
        ];
    }

    // A proxy may write the visitor's address with its port, as Azure's gateways do.
    #[DataProvider('writtenWithAPort')]
    public function testAnAddressWrittenWithItsPortIsRefusedThroughXff(string $written, string $asked): void
    {
        $stub = self::serving(Stub::answer($asked, ['is_vpn' => true]));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: Selectors::xff(),
            blockCondition: ['isVpn' => true],
        ));
        $request = self::request(['X-Forwarded-For' => $written]);

        self::assertSame(403, self::pass($middleware, $request)->getStatusCode());
        self::assertSame(["/{$asked}"], $stub->calls);
        self::assertSame($asked, InternetDataMiddleware::lookup($request)?->ip);
    }

    // Symfony's accessor takes the port off a trusted proxy's entry itself, so the default selector
    // is handed none.
    #[DataProvider('writtenWithAPort')]
    public function testTheDefaultSelectorBehindATrustedProxyReadsNoPort(string $written, string $asked): void
    {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $stub = self::serving(Stub::answer($asked, ['is_vpn' => true]));
            $middleware = self::middleware(new MwOptions(
                client: self::client($stub),
                blockCondition: ['isVpn' => true],
            ));
            $request = self::request(['X-Forwarded-For' => $written]);

            self::assertSame($asked, (Selectors::default())($request));
            self::assertSame(403, self::pass($middleware, $request)->getStatusCode());
            self::assertSame(["/{$asked}"], $stub->calls);
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public static function forwardedChains(): iterable
    {
        $chain = self::corpus()['shortForwardedFor'];
        foreach ($chain['cases'] as $case) {
            yield "depth {$case['depth']}" => [$chain['peer'], $chain['header'], $case];
        }
        yield 'missing header' => [$chain['peer'], null, $chain['missing']];
    }

    /** @param array{depth:int, asked:string, warnings:int} $case */
    #[DataProvider('forwardedChains')]
    public function testShortForwardedChainsUseTheConnectionEvenWhenEveryProxyIsTrusted(
        string $peer,
        ?string $header,
        array $case,
    ): void {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['0.0.0.0/0', '::/0'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $asked = $case['asked'];
            $stub = self::serving(Stub::answer($asked));
            $warnings = [];
            $middleware = self::middleware(new MwOptions(
                client: self::client($stub),
                ipSelector: Selectors::xff($case['depth']),
                blockCondition: ['location' => ['country' => 'AT']],
                onWarn: static function (string $message) use (&$warnings): void {
                    $warnings[] = $message;
                },
            ));

            for ($i = 0; $i < 2; $i++) {
                $request = self::request($header === null ? [] : ['X-Forwarded-For' => $header], $peer);
                if ($header !== null) {
                    self::assertSame(explode(',', $header)[0], (Selectors::default())($request));
                }
                self::assertSame(403, self::pass($middleware, $request)->getStatusCode());
                self::assertSame($asked, InternetDataMiddleware::lookup($request)?->ip);
            }
            self::assertSame(["/{$asked}", "/{$asked}"], $stub->calls);
            self::assertCount($case['warnings'], $warnings);
            foreach ($warnings as $warning) {
                self::assertStringContainsString('X-Forwarded-For', $warning);
                self::assertStringContainsString('depth', $warning);
                self::assertStringNotContainsString($peer, $warning);
                foreach ($header === null ? [] : explode(',', $header) as $ip) {
                    self::assertStringNotContainsString(trim($ip), $warning);
                }
            }
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    // RFC 9110 section 5.3: repeated header lines are one list. A runtime that hands the framework each
    // line as its own value (RoadRunner, FrankenPHP) must not let the first, which the caller wrote,
    // stand in front of the proxy's: depth 1 is the last hop, 8.8.4.4, and a public address is
    // asked about rather than answered locally.
    public function testARepeatedXForwardedForIsOneListForTheHopCount(): void
    {
        $stub = self::serving(Stub::answer('8.8.4.4'));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: Selectors::xff(1),
        ));
        $request = self::request();
        $request->headers->set('X-Forwarded-For', ['6.6.6.6', '8.8.4.4']);
        self::assertCount(2, $request->headers->all('x-forwarded-for'), 'the request holds two lines');
        self::pass($middleware, $request);

        self::assertSame('8.8.4.4', InternetDataMiddleware::lookup($request)?->ip);
        self::assertSame(['/8.8.4.4'], $stub->calls, 'the lookup that reached the API asked for the last hop');
    }

    public function testAHeaderSelectorReadsTheEdgeThatWritesIt(): void
    {
        $stub = self::serving(Stub::answer('146.70.116.131'));
        $middleware = self::middleware(new MwOptions(
            client: self::client($stub),
            ipSelector: Selectors::header('CF-Connecting-IP'),
        ));
        $request = self::request(['CF-Connecting-IP' => '146.70.116.131']);
        self::pass($middleware, $request);
        self::assertSame('146.70.116.131', InternetDataMiddleware::lookup($request)?->ip);
    }

    // The corpus's `failedLookups`, through the middleware: the request goes on with nothing attached
    // (or is refused under failClosed), and the failure is said once a minute at its own level.
    public function testAFailedLookupIsSaidAtItsLevelOnceAMinute(): void
    {
        $failed = self::corpus()['failedLookups'];
        self::assertNotEmpty($failed['cases']);
        foreach ($failed['cases'] as $case) {
            foreach ([false, true] as $closed) {
                $why = "{$case['name']}, " . ($closed ? 'failClosed' : 'fail open');
                $errors = $warnings = [];
                $stub = new Stub(Stub::lookups([self::PUBLIC_IP => [
                    'status' => $case['status'], 'headers' => $case['headers'], 'body' => $case['body'],
                ]]));
                $middleware = self::middleware(new MwOptions(
                    client: self::client($stub),
                    ipSelector: fn (Request $r): string => self::PUBLIC_IP,
                    blockCondition: self::toIdiom($failed['condition']),
                    failClosed: $closed,
                    onWarn: function (string $m) use (&$warnings): void {
                        $warnings[] = $m;
                    },
                    onError: function (string $m) use (&$errors): void {
                        $errors[] = $m;
                    },
                ));
                for ($i = 0; $i < 4; $i++) {
                    $request = self::request();
                    self::assertSame($closed ? 403 : 200, self::pass($middleware, $request)->getStatusCode(), $why);
                    self::assertNull(InternetDataMiddleware::lookup($request)?->result, $why);
                }
                $said = ['error' => $errors, 'warn' => $warnings];
                foreach ($said as $level => $lines) {
                    $want = ($case['log']['level'] ?? null) === $level ? 1 : 0;
                    self::assertCount($want, $lines, "{$why}: {$level}");
                    foreach ($lines as $line) {
                        self::assertStringContainsString("a lookup raised {$case['log']['names']}", $line, $why);
                    }
                }
            }
        }
    }

    public function testALongAgentIsCutBeforeItIsSent(): void
    {
        $long = self::corpus()['longAgent'];
        foreach ($long['agents'] as $agent) {
            $header = $agent['prefix'] . str_repeat($agent['repeat'], $agent['times']);
            $stub = self::serving(Stub::answer(self::PUBLIC_IP, ['is_vpn' => true]));
            $middleware = self::middleware(new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r): string => $long['ip'],
                blockCondition: self::toIdiom($long['condition']),
                allowBots: true,
                onWarn: static function (string $m): void {
                },
            ));

            $response = self::pass($middleware, self::request(['User-Agent' => $header]));

            self::assertSame(403, $response->getStatusCode());
            self::assertCount($long['expect']['requests'], $stub->calls);
            parse_str($stub->requests[0]->getUri()->getQuery(), $query);
            self::assertSame(substr($header, 0, $agent['sentBytes']), $query['user_agent'] ?? null);
        }
    }

    // `php artisan config:cache` writes the config with var_export() and requires it back, which a
    // closure cannot survive.
    public function testASelectorInTheConfigSurvivesConfigCache(): void
    {
        $config = ['header' => Selectors::header('CF-Connecting-IP'), 'xff' => Selectors::xff(1)];
        $request = self::request([
            'CF-Connecting-IP' => self::PUBLIC_IP,
            'X-Forwarded-For' => '203.0.113.9, 150.172.238.178',
        ]);
        $want = ['header' => self::PUBLIC_IP, 'xff' => '150.172.238.178'];

        $file = (string) tempnam(sys_get_temp_dir(), 'config');
        file_put_contents($file, '<?php return ' . var_export($config, true) . ';' . PHP_EOL);
        try {
            $cached = require $file;
        } finally {
            unlink($file);
        }

        foreach ($want as $name => $ip) {
            self::assertSame($ip, $config[$name]($request), "{$name}, as configured");
            self::assertSame($ip, $cached[$name]($request), "{$name}, from the cache");
        }
    }

    public function testCorpusConditions(): void
    {
        // Decoded with objects too, so a detail served as `{}` is not sent as `[]`.
        $wire = json_decode(
            (string) file_get_contents(__DIR__ . '/../testdata/testdata.json'),
            false,
            512,
            JSON_THROW_ON_ERROR
        )->middleware->conditions;
        foreach (self::corpus()['conditions'] as $i => $case) {
            $why = "{$case['name']}: {$case['why']}";
            $ip = $case['bogon'] ?? $case['body']['ip'];
            $stub = self::serving(isset($case['body']) ? $wire[$i]->body : ['ip' => $ip]);
            $warnings = [];
            $middleware = self::middleware(new MwOptions(
                client: self::client($stub),
                ipSelector: fn (Request $r) => $ip,
                blockCondition: self::toIdiom($case['condition']),
                onWarn: function (string $m) use (&$warnings): void {
                    $warnings[] = $m;
                },
            ));
            $response = self::pass($middleware, self::request());
            self::assertSame($case['expect']['blocked'] ? 403 : 200, $response->getStatusCode(), $why);

            $reported = array_values(array_filter(
                $warnings,
                static fn (string $m): bool => str_contains($m, 'does not include')
            ));
            self::assertCount($case['expect']['missing'] === [] ? 0 : 1, $reported, $why);
        }
    }

    public function testCorpusRefusesAConditionThatConstrainsNothing(): void
    {
        foreach (self::corpus()['invalidConditions'] as $case) {
            $refused = false;
            try {
                self::middleware(new MwOptions(blockCondition: self::toIdiom($case['condition'])));
            } catch (\InvalidArgumentException $e) {
                $refused = str_contains($e->getMessage(), 'constrains nothing');
            }
            self::assertTrue($refused, "{$case['name']}: {$case['why']}");
        }
    }
}
