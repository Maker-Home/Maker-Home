<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Api\AddressDetails;
use App\Support\SignIn\CurrentAccessToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;

/**
 * The base of the tests of the flows the server's pages and a first-party frontend's operations both
 * run: beside the pages through the whole kernel, a call of a flow as a first-party frontend's operation
 * makes it, on the browser session the pages' cookie names, with the frontend's address kept on the
 * request where the first-party step keeps it.
 */
abstract class FlowsTestCase extends SecondFactorPagesTestCase
{
    /** The address a first-party frontend's calls state as its own, in the tests. */
    protected const string FRONTEND_ORIGIN = 'https://frontend.example.org';

    /**
     * Run a flow as a first-party frontend's call does, on the browser's session, as a request of its
     * own; the browser keeps the session the call leaves, under a new id where the flow gave it one.
     *
     * @template T
     *
     * @param  \Closure(Request): T  $act  What the call does with its request.
     * @return T
     */
    protected function firstParty(\Closure $act): mixed
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $store = $this->app->make('session.store');
        if ($this->cookie !== null) {
            $store->setId($this->cookie);
        }
        $store->start();
        $request = Request::create('/api/v1/frontendReauthentications', 'POST', server: ['REMOTE_ADDR' => $this->browserAddress]);
        $request->setLaravelSession($store);
        $request->attributes->set(Reauthenticating::FIRST_PARTY_ORIGIN, self::FRONTEND_ORIGIN);
        (new AddressDetails($this->browserAddress))->keepOn($request);
        $this->swap('request', $request);
        $done = $act($request);
        $store->save();
        $this->cookie = $store->getId();

        return $done;
    }

    /**
     * A reauthentication asked as a first-party frontend asks it, with no address to come back to and no state.
     *
     * @param  SignInSession  $session  The browser's sign-in session, which the frontend's token names.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  The operation's path parameters, by name; none by default.
     */
    protected function askedWithNoAddress(SignInSession $session, string $operationId = 'registerClient', array $pathParameters = []): Reauthentication
    {
        $now = CarbonImmutable::now();
        $token = new CurrentAccessToken('a-token-of-the-test', null, [TokenScope::Everything], $now, $now->addHour(), $session);
        $reauthentication = $this->app->make(ReauthenticationRepository::class)->request($token, $operationId, $pathParameters);
        $this->assertInstanceOf(Reauthentication::class, $reauthentication);

        return $reauthentication;
    }

    /**
     * A reauthentication, read afresh.
     *
     * @param  Reauthentication  $reauthentication  The reauthentication.
     */
    protected function reauthenticationNow(Reauthentication $reauthentication): Reauthentication
    {
        return (new Reauthentication)->newQuery()->whereKey($reauthentication->id)->firstOrFail();
    }

    /**
     * End every open browser session of a person the whole run shares, such as the sample admin, so the
     * tests that read that person's sessions find none of this test's.
     *
     * @param  Person  $person  The person.
     */
    protected function endSessionsOf(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            foreach ($this->sessionsOf($person) as $session) {
                $this->app->make(SignInSessionRepository::class)->end($session, SignInSessionEnd::SignedOut);
            }
        });
    }
}
