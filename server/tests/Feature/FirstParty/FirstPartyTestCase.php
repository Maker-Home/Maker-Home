<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\FirstParty\FirstPartySampleOperations;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\FirstParty\SecretSearches;

/**
 * The base of the first-party step's integration tests: the sample first-party operations through the
 * whole kernel, called through a frontend of the test's own with a marked key, on the database session
 * store production uses. Each call is a request of its own, as in a new process: the session store and
 * the guards start afresh and find the browser only by the handle the call states.
 */
abstract class FirstPartyTestCase extends SignInTestCase
{
    use SecretSearches;

    protected MarkedFrontends $frontends;

    protected MarkedFrontend $frontend;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make('config')->set('session.driver', 'database');
        FirstPartySampleOperations::register();
        $this->frontends = $this->app->make(MarkedFrontends::class);
        $this->frontend = $this->frontends->make();
    }

    /**
     * Call an operation as a request of its own, the browser's session and the guards made afresh.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * The handle an answer gives the browser.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function handleOf(TestResponse $response): string
    {
        $handle = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
        $this->assertIsString($handle, 'The answer carries the browser\'s handle.');

        return $handle;
    }

    /**
     * Whether the session store holds a row for a handle.
     *
     * @param  string  $handle  The handle.
     */
    protected function hasRow(string $handle): bool
    {
        return DB::table('laravel_sessions')->where('id', $handle)->exists();
    }
}
