<?php

declare(strict_types=1);

namespace InternetData\Laravel\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as Answer;
use Illuminate\Http\Request;
use InternetData\Client;
use InternetData\Laravel\InternetDataMiddleware;
use InternetData\Laravel\InternetDataServiceProvider;
use InternetData\Options as ClientOptions;
use Orchestra\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Response;

/** The README's middleware for a crawler whose agent was withheld, run as it is written there. */
final class ReadmeCrawlerTest extends TestCase
{
    private const PUBLIC_IP = '146.70.116.130';

    protected function getPackageProviders($app): array
    {
        return [InternetDataServiceProvider::class];
    }

    private static function loadFromReadme(): string
    {
        $class = 'App\\Http\\Middleware\\RefuseUnverifiedCrawlers';
        if (!class_exists($class, false)) {
            $readme = (string) file_get_contents(__DIR__ . '/../README.md');
            self::assertSame(
                1,
                preg_match('/```php\n(namespace App\\\\Http\\\\Middleware;\n(?:(?!```).)*)```/s', $readme, $m),
                'the README no longer shows the middleware for a withheld agent',
            );
            $file = (string) tempnam(sys_get_temp_dir(), 'readme');
            file_put_contents($file, "<?php\n" . $m[1]);
            require $file;
            unlink($file);
        }
        return $class;
    }

    public function testACrawlerWhoseAgentWasWithheldIsRefused(): void
    {
        // A plan that answers `bot`, for an address that is no bot's.
        self::assertSame([200, 200, 200, 200, 403], $this->visits(['is_bot' => false, 'bot' => new \stdClass()]));
    }

    public function testAPlanWithoutBotRefusesNobody(): void
    {
        self::assertSame([200, 200, 200, 200, 200], $this->visits([]));
    }

    /**
     * @param array<string, mixed> $members
     * @return list<int>
     */
    private function visits(array $members): array
    {
        $answers = array_fill(0, 5, new Answer(200, [], (string) json_encode(Stub::answer(self::PUBLIC_IP, $members))));
        $this->app['config']->set('internetdata.client', new Client(new ClientOptions(
            apiKey: 'k',
            httpClient: new GuzzleClient(['handler' => HandlerStack::create(new MockHandler($answers))]),
            cache: false,
        )));
        $this->app['config']->set('internetdata.allow_bots', true);
        $this->app['config']->set('internetdata.cache_store', false);
        $this->app['config']->set('internetdata.on_warn', static function (string $line): void {
        });
        $first = $this->app->make(InternetDataMiddleware::class);
        $second = new (self::loadFromReadme())();

        $statuses = [];
        for ($i = 1; $i <= 5; $i++) {
            $request = Request::create('/', server: [
                'REMOTE_ADDR' => self::PUBLIC_IP,
                'HTTP_USER_AGENT' => "Googlebot/2.{$i}",
            ]);
            $statuses[] = $first->handle(
                $request,
                fn (Request $r): Response => $second->handle($r, fn (): Response => new Response('ok')),
            )->getStatusCode();
        }
        return $statuses;
    }
}
