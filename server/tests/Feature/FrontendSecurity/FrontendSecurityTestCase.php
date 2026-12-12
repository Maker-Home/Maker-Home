<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\ActorContext;
use App\Contracts\Notifications\Notifier;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Api\AddressDetails;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignInPages\ReauthenticationOutcome;
use App\Support\SignInPages\SignInPagesQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The base of the frontendSecurity tag's tests: a person signed in through a first-party frontend of the
 * test's own, so each call carries the frontend's marked key, the address it states, its own address, the
 * browser's handle and the person's token, as the frontend's security pages will send them. A reauthentication
 * is asked as that frontend asks it, with no address to come back to, and given either by the sign-in
 * part's own record of it or through the reauthentication flow the frontend's dialog calls.
 */
abstract class FrontendSecurityTestCase extends FirstPartyTestCase
{
    /** The password the test's people sign in with. */
    protected const string PASSWORD = 'correct horse battery staple';

    protected RecordingNotifier $notifier;

    protected SignInPagesQueue $queue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->queue = new SignInPagesQueue('frontendSecurity'.Str::random(12));
        $this->swap(SignInPagesQueue::class, $this->queue);
    }

    /**
     * Work the sign-in pages' queue of this test until it is empty, as a worker would.
     *
     * @return int How many jobs were taken.
     */
    protected function workQueue(): int
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue->name)->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue->name, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(50, $taken, 'The job queue drains.');
        }
        // The worker ends the actor it acted as; the test goes on acting as it did before.
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());

        return $taken;
    }

    /**
     * How many jobs wait on this test's queue.
     */
    protected function waitingJobs(): int
    {
        return DB::table('jobs')->where('queue', $this->queue->name)->count();
    }

    /**
     * A person signed in through the test's frontend: the browser's handle signed in to the session their
     * token names.
     *
     * @param  ?Person  $person  Who signs in; a new person with a sign-in and a password when null.
     * @param  bool  $secondFactor  Whether they sign in with an authenticator app, which the fixture sets up
     *                              for them; with their password alone when false.
     * @return array{person: Person, session: SignInSession, handle: string, headers: array<string, string>}
     */
    protected function throughFrontend(?Person $person = null, bool $secondFactor = true): array
    {
        if ($person === null) {
            $person = $this->people->withSignIn();
            $this->givePassword($person, self::PASSWORD);
        }
        $signedIn = $this->callers->signedIn($person, secondFactor: $secondFactor);
        $handle = $this->frontends->signedInHandle($this->frontend, $signedIn['session']);

        return [
            'person' => $person,
            'session' => $signedIn['session'],
            'handle' => $handle,
            'headers' => $this->frontend->headers($handle, $signedIn['headers']),
        ];
    }

    /**
     * The headers of the same browser under another handle, such as the new one a reauthentication by password gives.
     *
     * @param  array{headers: array<string, string>}  $browser  The browser as signed in.
     * @param  string  $handle  The handle to state.
     * @return array<string, string>
     */
    protected function underHandle(array $browser, string $handle): array
    {
        return [...$browser['headers'], 'MH-Browser-Session' => $handle];
    }

    /**
     * Set a person's password, as the sign-in part sets one.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password.
     */
    protected function givePassword(Person $person, string $password): void
    {
        DB::transaction(function () use ($person, $password): void {
            $this->app->make(Passwords::class)->set($person, $password);
        });
    }

    /**
     * Ask a reauthentication for one of the tag's operations on a person's record, as the frontend's dialog asks
     * it: with no address to come back to and no state.
     *
     * @param  SignInSession  $session  The session the browser is signed in to, which the token names.
     * @param  string  $operationId  The operation.
     * @param  Person  $person  The person the path names.
     */
    protected function askReauthentication(SignInSession $session, string $operationId, Person $person): Reauthentication
    {
        $now = CarbonImmutable::now();
        $token = new CurrentAccessToken('a-token-of-the-test', null, [TokenScope::Everything], $now, $now->addHour(), $session);
        $reauthentication = $this->app->make(ReauthenticationRepository::class)->request($token, $operationId, ['personId' => $person->public_id]);
        $this->assertInstanceOf(Reauthentication::class, $reauthentication);

        return $reauthentication;
    }

    /**
     * Ask a reauthentication and record it given with a second factor, as the sign-in part records one.
     *
     * @param  SignInSession  $session  The session the browser is signed in to.
     * @param  string  $operationId  The operation.
     * @param  Person  $person  The person the path names.
     */
    protected function proven(SignInSession $session, string $operationId, Person $person): Reauthentication
    {
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $reauthentication = $this->askReauthentication($session, $operationId, $person);
        $this->assertInstanceOf(Reauthentication::class, $reauthentications->grant($reauthentication, $session, SignInFactor::AuthenticatorCode));

        return $reauthentication;
    }

    /**
     * Give a reauthentication by password through the reauthentication flow, as the frontend's dialog gives it on a call through
     * the frontend, in the browser the handle names: the handle the browser has afterwards.
     *
     * @param  string  $handle  The browser's handle.
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  string  $password  The password typed, which is the password in use.
     * @return array{0: ReauthenticationOutcome, 1: string}
     */
    protected function grantByPassword(string $handle, Reauthentication $reauthentication, string $password): array
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $store = $this->app->make('session.store');
        $store->setId($handle);
        $store->start();
        $request = Request::create('/api/v1/frontendReauthentications/'.$reauthentication->public_id.'/answers', 'POST', server: ['REMOTE_ADDR' => '203.0.113.40']);
        $request->setLaravelSession($store);
        $request->attributes->set(Reauthenticating::FIRST_PARTY_ORIGIN, $this->frontend->origin);
        (new AddressDetails('203.0.113.40'))->keepOn($request);
        $this->swap('request', $request);
        $outcome = $this->app->make(Reauthenticating::class)->byPassword($request, $reauthentication->public_id, $password);
        $store->save();

        return [$outcome, $store->getId()];
    }

    /**
     * The tag's path for one of a person's records.
     *
     * @param  Person  $person  The person.
     * @param  string  $tail  The rest of the path.
     */
    protected function pathOf(Person $person, string $tail): string
    {
        return '/api/v1/people/'.$person->public_id.'/'.$tail;
    }

    /**
     * Assert an answer is refused as not permitted, in the one envelope.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function assertRefused(TestResponse $response): void
    {
        $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
