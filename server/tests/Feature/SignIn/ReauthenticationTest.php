<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\ReauthenticationService;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Refusal;
use App\Support\SignIn\PendingReauthenticationUses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reauthentications (docs/design.md SEC-59, API-13, API-24) and the operation requestReauthentication: a client
 * asks for a reauthentication for one operation and its records, the person gives it on the sign-in pages, and it
 * is recorded on the token's sign-in session. One given for an operation that asks each time counts for
 * one call of it on those records, claimed at the start of that call's transaction, and never as a
 * recent reauthentication; one given for an operation that asks for a recent reauthentication is a recent reauthentication within the
 * setting; a token that cannot give a reauthentication, a personal token's, never has one. A reauthentication is given only by
 * the browser signed in to its own session, while it waits, with a factor that person may use.
 */
final class ReauthenticationTest extends SignInTestCase
{
    public function test_a_reauthentication_is_asked_for_with_the_page_to_give_it_on_and_its_time(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->settings->set('reauthenticationRequestSeconds', 600);

        $response = $this->ask($signedIn, 'changeClient', ['clientId' => $signedIn['client']->public_id]);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(url('/signIn/reauthentication/'.$response->json('id')), $response->json('reauthenticationAddress'));
        $this->assertSame(now()->utc()->addMinutes(10)->format('Y-m-d\TH:i'), substr((string) $response->json('expiresAt'), 0, 16));
        $reauthentication = (new ReauthenticationRecord)->newQuery()->where('public_id', $response->json('id'))->firstOrFail();
        $this->assertSame($signedIn['session']->id, $reauthentication->sign_in_session_id);
        $this->assertSame([$signedIn['client']->public_id], $reauthentication->record_ids);
        $this->assertSame(1, $this->entries('reauthentication', $reauthentication->public_id, 'created'));
    }

    public function test_a_reauthentication_is_refused_for_an_operation_that_asks_none_and_an_address_not_registered(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->ask($signedIn, 'listClients', [])->assertStatus(422)->assertJsonPath('error.code', 'noReauthenticationAsked');
        $this->ask($signedIn, 'noSuchOperation', [])->assertStatus(422)->assertJsonPath('error.code', 'noReauthenticationAsked');
        $this->ask($signedIn, 'registerClient', [], 'https://elsewhere.example.org/back')->assertStatus(422)->assertJsonPath('error.code', 'returnAddressRefused');
        $this->ask($signedIn, 'changeClient', [])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pathParameters']]]);
        $this->ask($signedIn, 'registerClient', ['clientId' => 'x'])->assertStatus(400);
        $this->assertSame(0, (new ReauthenticationRecord)->newQuery()->where('sign_in_session_id', $signedIn['session']->id)->count());
    }

    public function test_an_operation_that_asks_a_recent_one_in_its_own_code_in_some_cases_is_asked_by_its_name_and_given_a_recent_one(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $area = ['areaId' => 'Area000000000000000000a'];
        $caller = $this->callerOf($signedIn['headers']);
        $this->assertSame(Reauthentication::None, $this->declaredReauthentication('retireArea'), 'Retiring an area asks one only where hardware moves.');
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'retireArea', array_values($area)));

        $this->give($this->ask($signedIn, 'retireArea', $area));

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'retireArea', array_values($area)));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'raiseInvoice', []), 'What is given is a recent reauthentication.');
    }

    public function test_asking_refuses_an_undeclared_field_a_personal_token_and_no_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $body = ['operationId' => 'registerClient', 'pathParameters' => (object) [], 'returnAddress' => $signedIn['client']->redirect_uris[0], 'state' => 'state-of-the-sample-client'];

        $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [...$body, 'factor' => 'password'], $signedIn['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['factor']]]);
        $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', $body)->assertStatus(401);
    }

    public function test_a_reauthentication_given_counts_once_for_its_operation_and_records_and_nothing_else(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $this->give($this->ask($signedIn, 'changeClient', ['clientId' => 'ClientOne000000000000a']));
        $caller = $this->callerOf($signedIn['headers']);

        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeClient', ['ClientTwo000000000000a']));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeClient', ['ClientOne000000000000a']));
        $this->assertTrue(DB::transaction(static fn (): bool => $verifier->claim()));

        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeClient', ['ClientOne000000000000a']), 'It was claimed by the call that committed.');
    }

    public function test_a_reauthentication_given_each_time_is_not_a_recent_reauthentication_and_one_asked_for_a_recent_operation_is(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $caller = $this->callerOf($signedIn['headers']);
        $this->give($this->ask($signedIn, 'changeOwnPassword', ['personId' => $signedIn['person']->public_id]));

        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'listIncomingWebhooks', []), 'A reauthentication for one call does not count as a recent reauthentication for any other.');

        $this->give($this->ask($signedIn, 'listIncomingWebhooks', []));

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'listIncomingWebhooks', []));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'readIncomingWebhook', ['Inc0mingWebhook0000000a']));
    }

    public function test_an_operation_that_asks_a_recent_one_of_others_alone_is_asked_by_its_name_and_what_is_given_is_a_recent_reauthentication(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $caller = $this->callerOf($signedIn['headers']);
        $membership = ['membershipId' => 'Membership000000000000a'];

        $this->ask($signedIn, 'payInvoiceWithSavedMethod', ['invoiceId' => 'Invoice00000000000000a'])->assertStatus(201);
        $this->ask($signedIn, 'takeItem', ['personId' => $signedIn['person']->public_id])->assertStatus(201);
        $this->ask($signedIn, 'reactivateMembership', $membership)->assertStatus(201);
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'cancelMembership', array_values($membership)), 'Asked for and not given, it counts for nothing.');

        $this->give($this->ask($signedIn, 'cancelMembership', $membership));

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'cancelMembership', array_values($membership)));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::RecentForOthers, 'payInvoiceWithSavedMethod', ['Invoice00000000000000b']));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'raiseInvoice', []), 'It stands for every action that asks a recent one.');
    }

    public function test_one_reauthentication_given_for_another_operation_lets_through_each_admin_action_that_asks_a_standing_one(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $standing = ['settleChargeByHand', 'settleRefundByHand', 'addHardware', 'createReportSchedule', 'returnToolToService', 'returnAreaToService'];
        $caller = $this->callerOf($signedIn['headers']);
        foreach ($standing as $id) {
            $this->assertFalse($verifier->hasReauthentication($caller, $this->declaredReauthentication($id), $id, ['Record0000000000000000a']), "{$id} is refused with no reauthentication.");
        }

        $this->give($this->ask($signedIn, 'listIncomingWebhooks', []));

        $caller = $this->callerOf($signedIn['headers']);
        foreach ($standing as $id) {
            $this->assertSame(Reauthentication::Recent, $this->declaredReauthentication($id), "{$id} asks a standing reauthentication.");
            $this->assertTrue($verifier->hasReauthentication($caller, $this->declaredReauthentication($id), $id, ['Record0000000000000000a']), "{$id} is let through by one given for another operation.");
        }
    }

    public function test_of_two_calls_holding_one_reauthentication_the_second_finds_it_claimed_and_is_refused(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->give($this->ask($signedIn, 'registerClient', []));
        $caller = $this->callerOf($signedIn['headers']);
        $first = $this->app->make(ReauthenticationService::class, ['pending' => new PendingReauthenticationUses]);
        $second = $this->app->make(ReauthenticationService::class, ['pending' => new PendingReauthenticationUses]);
        $this->assertTrue($first->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        $this->assertTrue($second->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []), 'Both calls pass the step before either claims.');

        $this->assertTrue(DB::transaction(static fn (): bool => $first->claim()));

        $this->assertFalse(DB::transaction(static fn (): bool => $second->claim()));
        $this->assertSame(1, DB::table('reauthentication_uses')->join('reauthentications', 'reauthentications.id', '=', 'reauthentication_uses.reauthentication_id')->where('reauthentications.sign_in_session_id', $signedIn['session']->id)->count());
    }

    public function test_a_call_that_rolls_back_leaves_its_reauthentication_unused(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $this->give($this->ask($signedIn, 'registerClient', []));
        $caller = $this->callerOf($signedIn['headers']);

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        DB::beginTransaction();
        $this->assertTrue($verifier->claim());
        DB::rollBack();

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []), 'The claim rolled back with the call that made it.');
    }

    public function test_a_reauthentication_counts_only_within_its_time_and_one_not_given_never_does(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $caller = $this->callerOf($signedIn['headers']);
        $asked = $this->ask($signedIn, 'registerClient', []);
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'registerClient', []));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        $this->give($asked);
        $this->settings->set('reauthenticationSeconds', 300);

        $this->travel(301)->seconds();

        $caller = $this->callerOf($signedIn['headers']);
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'registerClient', []));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
    }

    public function test_a_reauthentication_given_once_stands_for_an_hour_for_every_action_that_asks_a_recent_one_and_never_for_one_asked_each_time(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $this->give($this->ask($signedIn, 'assignMembership', []));
        $own = [$signedIn['person']->public_id];
        $this->give($this->ask($signedIn, 'changeOwnPassword', ['personId' => $own[0]]));

        $this->travel(50)->minutes();

        $caller = $this->callerOf($this->freshTokenOf($signedIn));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'raiseInvoice', []), 'Fifty minutes on, the reauthentication still stands.');
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'changeNotification', ['someNotification']));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'listLogEntries', []));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeOwnPassword', $own), 'A reauthentication for one call is used within minutes, and a standing reauthentication never covers it.');

        $this->travel(20)->minutes();

        $caller = $this->callerOf($this->freshTokenOf($signedIn));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'raiseInvoice', []), 'Seventy minutes on, it no longer stands.');
    }

    public function test_a_reauthentication_asked_for_waits_only_its_time_and_only_on_a_live_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $this->settings->set('reauthenticationRequestSeconds', 600);
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $late = $this->ask($signedIn, 'registerClient', []);
        $ended = $this->ask($other, 'registerClient', []);
        $this->callOperation('DELETE', '/api/v1/people/'.$other['person']->public_id.'/signInSessions', headers: $other['headers'])->assertStatus(204);

        $this->assertNotNull($reauthentications->findPendingForBrowser((string) $late->json('id'), $signedIn['session']), 'A reauthentication on a live session waits within its time.');
        $this->assertNull($reauthentications->findPendingForBrowser((string) $ended->json('id'), $other['session']), 'A reauthentication on an ended session waits no more, within its time.');
        $this->travel(601)->seconds();

        $this->assertNull($reauthentications->findPendingForBrowser((string) $late->json('id'), $signedIn['session']));
        $this->assertNull($reauthentications->findPendingForBrowser((string) $ended->json('id'), $other['session']));
    }

    public function test_a_reauthentication_is_given_only_by_the_browser_of_its_own_session_and_only_while_it_waits(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $asked = $this->ask($signedIn, 'registerClient', []);
        $reauthentication = $reauthentications->findPendingForBrowser((string) $asked->json('id'), $signedIn['session']);
        $this->assertNotNull($reauthentication);

        $this->assertNull($reauthentications->findPendingForBrowser((string) $asked->json('id'), $other['session']), 'Another session\'s browser does not see it.');
        $byAnother = $reauthentications->grant($reauthentication, $other['session'], SignInFactor::AuthenticatorCode);
        $given = $reauthentications->grant($reauthentication, $signedIn['session'], SignInFactor::AuthenticatorCode);
        $again = $reauthentications->grant($reauthentications->findPendingForBrowser((string) $asked->json('id'), $signedIn['session']) ?? $reauthentication, $signedIn['session'], SignInFactor::AuthenticatorCode);

        $this->assertInstanceOf(Refusal::class, $byAnother);
        $this->assertSame('notFound', $byAnother->code->value);
        $this->assertInstanceOf(ReauthenticationRecord::class, $given);
        $this->assertInstanceOf(Refusal::class, $again, 'A reauthentication given once is no longer waiting.');
        $this->assertSame('notFound', $again->code->value);
        $this->assertSame(SignInFactor::AuthenticatorCode, (new ReauthenticationRecord)->newQuery()->whereKey($reauthentication->id)->firstOrFail()->given_with);
    }

    public function test_a_person_with_a_second_factor_gives_a_reauthentication_only_with_it(): void
    {
        $this->swap(SecondFactorStates::class, new class implements SecondFactorStates
        {
            /**
             * Everyone has one set up.
             *
             * @param  Person  $person  The person.
             */
            #[\Override]
            public function isSetUp(Person $person): bool
            {
                return true;
            }

            /**
             * Everyone.
             *
             * @param  list<Person>  $people  The people.
             * @return array<int, true>
             */
            #[\Override]
            public function listSetUp(array $people): array
            {
                return array_fill_keys(array_map(static fn (Person $person): int => $person->id, $people), true);
            }
        });
        foreach ([ReauthenticationService::class, ReauthenticationRepository::class, ReauthenticationVerifier::class] as $holdsSecondFactors) {
            $this->app->forgetInstance($holdsSecondFactors);
        }
        $signedIn = $this->callers->signedIn();
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $asked = $this->ask($signedIn, 'registerClient', []);
        $reauthentication = $reauthentications->findPendingForBrowser((string) $asked->json('id'), $signedIn['session']);
        $this->assertNotNull($reauthentication);

        $withPassword = $reauthentications->grant($reauthentication, $signedIn['session'], SignInFactor::Password);
        $withLink = $reauthentications->grant($reauthentication, $signedIn['session'], SignInFactor::EmailedLink);
        $withPasskey = $reauthentications->grant($reauthentication, $signedIn['session'], SignInFactor::PasskeyOrSecurityKey);

        $this->assertInstanceOf(Refusal::class, $withPassword);
        $this->assertSame('secondFactorNeeded', $withPassword->code->value);
        $this->assertInstanceOf(Refusal::class, $withLink);
        $this->assertInstanceOf(ReauthenticationRecord::class, $withPasskey);
    }

    public function test_a_live_personal_token_stands_for_a_reauthentication_of_either_type_and_a_revoked_one_for_none(): void
    {
        $personal = $this->callers->withPersonalToken();
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $caller = $this->callerOf($personal['headers']);

        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Recent, 'registerClient', []));
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::RecentForOthers, 'registerClient', []));
        $this->assertSame(0, DB::table('reauthentications')->where('sign_in_session_id', $personal['session']->id)->count(), 'Nothing is recorded for it.');

        $this->app->make(PersonalTokenService::class)->revoke($personal['person'], $personal['session'], $personal['person']->publicId());
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'registerClient', []));
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Recent, 'registerClient', []));
    }

    /**
     * The reauthentication an operation declares on its route.
     *
     * @param  string  $operationId  The operation.
     */
    private function declaredReauthentication(string $operationId): Reauthentication
    {
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            if ($operations->isOperation($route) && $operations->operationId($route) === $operationId) {
                return $operations->read($route)->reauthentication;
            }
        }
        $this->fail("No route declares {$operationId}.");
    }

    /**
     * Ask for a reauthentication through the operation.
     *
     * @param  array{session: SignInSession, client: Client, headers: array<string, string>}  $caller  The caller.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     * @param  ?string  $returnAddress  Where to come back; the client's own when null.
     * @return TestResponse<Response>
     */
    private function ask(array $caller, string $operationId, array $pathParameters, ?string $returnAddress = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => $operationId,
            'pathParameters' => (object) $pathParameters,
            'returnAddress' => $returnAddress ?? $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
    }

    /**
     * Give a reauthentication asked for, as the sign-in page would: with the second factor, which the fixture's
     * callers have set up.
     *
     * @param  TestResponse<Response>  $asked  The answer that asked for it.
     */
    private function give(TestResponse $asked): void
    {
        $asked->assertStatus(201);
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $reauthentication = (new ReauthenticationRecord)->newQuery()->where('public_id', $asked->json('id'))->firstOrFail();
        $session = (new SignInSession)->newQuery()->whereKey($reauthentication->sign_in_session_id)->firstOrFail();
        $this->assertNotNull($reauthentications->findPendingForBrowser($reauthentication->public_id, $session));
        $this->assertInstanceOf(ReauthenticationRecord::class, $reauthentications->grant($reauthentication, $session, SignInFactor::AuthenticatorCode));
    }

    /**
     * A new token on the same sign-in session, as the client has after renewing the one that ended.
     *
     * @param  array{session: SignInSession, client: Client, secret: string, headers: array<string, string>}  $signedIn  The signed-in caller.
     * @return array<string, string> The headers that carry it.
     */
    private function freshTokenOf(array $signedIn): array
    {
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];
        $tokens = $this->callers->exchange($client, $this->callers->authorize($signedIn['session'], $client));

        return ['Authorization' => 'Bearer '.$tokens['access_token']];
    }

    /**
     * The caller some headers name.
     *
     * @param  array<string, string>  $headers  The headers.
     */
    private function callerOf(array $headers): Caller
    {
        Once::flush();
        $request = Request::create('/api/v1/clients', 'POST');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $caller = $this->app->make(CallerIdentifier::class)->identify($request);
        $this->assertInstanceOf(Caller::class, $caller);

        return $caller;
    }
}
