<?php

declare(strict_types=1);

namespace Tests;

use App\ApiClient\ApiClient;
use App\Services\Admin\CurrentPerson;
use App\Services\AppData\FrontendAppData;
use App\Services\SignIn\SignedInSession;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeApiTransport;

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
