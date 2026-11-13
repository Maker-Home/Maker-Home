<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of every test that boots the frontend's application. Each test gets a freshly booted
 * application, in the run's own world (Tests\TestRun). There is no database and no cleanup between
 * tests. Time comes from `ClockInterface`, bound to Carbon, so `travelTo()` moves it. A test of one
 * class with its collaborators faked extends PHPUnit's own TestCase instead.
 */
abstract class TestCase extends LaravelTestCase
{
    /**
     * Boot the application.
     */
    #[\Override]
    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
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
