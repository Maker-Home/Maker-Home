<?php

declare(strict_types=1);

namespace Tests;

use App\ApiClient\ApiClient;
use App\ApiClient\Session;
use App\Services\Admin\CurrentPerson;
use App\Services\AppData\FrontendAppData;
use App\Services\SignIn\SignedInSession;
use App\Support\Addresses\Addresses;
use App\Support\Admin\Home\Changelog;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeApiTransport;
use Tests\Support\RoutedApiTransport;
use Tests\Support\ScriptedApi;

/**
 * The base of every test that boots the frontend's application. Each test gets a freshly booted
 * application, in the run's own world (Tests\TestRun). There is no database and no cleanup between
 * tests. Time comes from `ClockInterface`, bound to Carbon, so `travelTo()` moves it. A test of one
 * class with its collaborators faked extends PHPUnit's own TestCase instead.
 *
 * Every page with a guided tour reads the tours the person has taken, and the first page after a sign-in
 * reads the theme they chose, each from the frontend's app data for them ({@see FrontendAppData}). A test
 * reads it, and who is calling for it, from a member system that is away, through a transport of their
 * own, so neither read is among the calls the test scripts, every tour is drawn as unknown and the theme
 * is the cookie's; a test of the tours or the theme themselves reads it through the test's own transport
 * ({@see self::readAppData()}).
 */
abstract class TestCase extends LaravelTestCase
{
    /** The answer of a member system that is away, which every test's read of the app data is given. */
    private const string AWAY = '{"error":{"code":"unavailable","message":"Later.","devMessage":"Away.","fields":{}}}';

    /**
     * The address of a session's page with its words (docs/design.md POR-24), which the page draws at: the
     * address by the id alone is answered with a permanent redirect to it. The words come from the session
     * the test scripted the API to answer, so a test opens the page in one request, as a browser lands on it.
     * Any other address is given back as it is.
     *
     * @param  string  $path  The page's address, as `/sessions/{id}`.
     */
    protected function sessionPage(string $path): string
    {
        if (preg_match('#^(https?://[^/]+)?/sessions/([A-Za-z0-9]+)$#', $path, $found) !== 1) {
            return $path;
        }
        $session = $this->scriptedTransport()?->scriptedSession($found[2]);
        if ($session === null) {
            return $path;
        }

        return $found[1].$this->app->make(Addresses::class)->session(Session::fromArray($session), false);
    }

    /**
     * The path of a program's page with the words of its name (docs/design.md POR-24), from the program the
     * test scripted readProgram to answer; the path by the id alone where none is scripted, which the page
     * answers with a permanent redirect.
     *
     * @param  string  $programId  The program's id.
     */
    protected function programAddress(string $programId): string
    {
        $name = $this->scriptedTransport()?->scriptedProgramName($programId);

        return $name === null
            ? $this->app->make(Addresses::class)->programById($programId, false)
            : $this->app->make(Addresses::class)->programNamed($programId, $name, false);
    }

    /**
     * The transport the test scripts, kept in its `api`, whether its class keeps it private or not; null
     * where it scripts none of these.
     */
    private function scriptedTransport(): ScriptedApi|RoutedApiTransport|null
    {
        if (! property_exists($this, 'api')) {
            return null;
        }
        $api = (new \ReflectionProperty($this, 'api'))->getValue($this);

        return $api instanceof ScriptedApi || $api instanceof RoutedApiTransport ? $api : null;
    }

    /**
     * The address of a session's page with its words, from the session's answer as the API gives it.
     *
     * @param  array<string, mixed>  $answer  The session's answer.
     * @param  bool  $absolute  Whether the address is whole, or the path alone.
     */
    protected function sessionAddress(array $answer, bool $absolute = true): string
    {
        return $this->app->make(Addresses::class)->session(Session::fromArray($answer), $absolute);
    }

    /**
     * Boot the application.
     */
    #[\Override]
    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->scoped(FrontendAppData::class, static function (Application $app): FrontendAppData {
            $away = new ApiClient(new FakeApiTransport([[503, self::AWAY]]));

            return new FrontendAppData(
                $away,
                new CurrentPerson($away, $app->make(SignedInSession::class), $app->make(LoggerInterface::class)),
                $app->make(FrontendWiring::class),
                $app->make(LoggerInterface::class),
            );
        });
        // No test reaches a network: an outbound HTTP request that no test faked fails the test that sent it.
        $app->make(Factory::class)->preventStrayRequests();
        // The checkout's own changelog, which mh changelog writes, is never read by a test.
        $app->bind(Changelog::class, static fn (Application $app): Changelog => new Changelog(sys_get_temp_dir().'/noChangelog.json', $app->make(ClockInterface::class), $app->make(LoggerInterface::class)));

        return $app;
    }

    /**
     * Forget what this test's application kept for the request before: the instances bound for a request
     * (the readers that asked for what a page draws, the person read) and the controllers made with them,
     * so the next request asks afresh, as a browser's next request does. The answers scripted are kept.
     */
    protected function asANewRequest(): void
    {
        $this->app->forgetScopedInstances();
        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * Read the frontend's app data for the person through the test's own transport, as the frontend does.
     */
    protected function readAppData(): void
    {
        $this->app->scoped(FrontendAppData::class);
    }

    /**
     * The answer sets one cookie, the session's, and what it holds once decrypted is a session id and
     * nothing else.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected static function assertTheOneCookieNamesASession(TestResponse $response): void
    {
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('__Host-mhSession', $cookies[0]->getName());
        $cookie = $response->getCookie('__Host-mhSession');
        self::assertNotNull($cookie);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', (string) $cookie->getValue());
    }
}
