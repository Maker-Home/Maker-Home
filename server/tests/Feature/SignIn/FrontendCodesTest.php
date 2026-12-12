<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FrontendCodes;
use App\Services\SignInPages\SignIns;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SignIn\IssuedSignInCode;
use Database\Fixtures\CallerFixture;
use Illuminate\Auth\AuthManager;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one-time code for a signed-in browser (docs/design.md API-13, API-14, API-15, D199): a browser
 * signed in through the sign-in pages' own sign-in gets a code, which is exchanged at the token address
 * for a token naming that sign-in session; no code for a browser not signed in, a session ended, a
 * person suspended, another client's return address or a removed client, or a challenge that is not
 * S256, and nothing written for any of them; and whether a set-up of a second factor is due.
 */
final class FrontendCodesTest extends SignInTestCase
{
    public function test_a_browser_signed_in_through_the_pages_sign_in_gets_a_code_whose_token_names_its_sign_in_session(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->browserSignedIn($person);
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();

        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertInstanceOf(IssuedSignInCode::class, $issued);
        $this->assertFalse($issued->secondFactorSetUpDue, 'A person who holds no role is led to no set-up.');
        $exchanged = $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $issued->code,
            'code_verifier' => $verifier,
        ]);
        $exchanged->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')])
            ->assertStatus(200)
            ->assertJsonPath('person.id', $person->public_id)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('clientId', $client['client']->public_id)
            ->assertJsonPath('scopes', ['everything']);
    }

    public function test_the_token_of_a_code_holds_the_scopes_the_authorization_address_grants_and_no_other(): void
    {
        $this->browserSignedIn($this->people->withSignIn());
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();
        $granted = array_values(array_map(static fn (TokenScope $scope): string => $scope->value, array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->grantedAtAuthorizationAddress())));

        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertInstanceOf(IssuedSignInCode::class, $issued);
        $exchanged = $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $issued->code,
            'code_verifier' => $verifier,
        ]);
        $exchanged->assertStatus(200);
        $current = $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')]);
        $current->assertStatus(200);
        $this->assertSame($granted, (array) $current->json('scopes'));
    }

    public function test_the_code_is_exchanged_only_with_the_verifier_its_challenge_was_made_from(): void
    {
        $this->browserSignedIn($this->people->withSignIn());
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        [$otherVerifier] = $this->pkce();

        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertInstanceOf(IssuedSignInCode::class, $issued);
        $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $issued->code,
            'code_verifier' => $otherVerifier,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_browser_not_signed_in_gets_no_code(): void
    {
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $codesBefore = DB::table('oauth_auth_codes')->count();

        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertRefused(RefusalCode::SignInNeeded, $issued);
        $this->assertSame($codesBefore, DB::table('oauth_auth_codes')->count(), 'No code is written.');
    }

    public function test_a_browser_whose_sign_in_session_has_ended_gets_no_code(): void
    {
        $session = $this->browserSignedIn($this->people->withSignIn());
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $this->app->make(SignInSessionRepository::class)->end($session, SignInSessionEnd::SignedOut);
        // The browser's next request finds the sign-in it keeps afresh.
        $this->app->make(AuthManager::class)->forgetGuards();

        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertRefused(RefusalCode::SignInNeeded, $issued);
        $this->assertSame(0, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count());
    }

    public function test_a_suspended_persons_browser_gets_no_code_though_the_request_found_it_signed_in(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->browserSignedIn($person);
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $this->assertInstanceOf(SignInSession::class, $this->app->make(SignIns::class)->current(), 'The guard holds the session it found for this request.');

        $this->app->make(SuspensionRepository::class)->suspend($person, 'For the test.', ActedBy::person($this->people->person()));
        $issued = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertRefused(RefusalCode::SignInNeeded, $issued);
        $this->assertSame(0, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count());
    }

    public function test_no_code_is_issued_to_another_clients_return_address_or_for_a_removed_client(): void
    {
        $session = $this->browserSignedIn($this->people->withSignIn());
        $client = $this->callers->client();
        $other = $this->callers->client();
        [, $challenge] = $this->pkce();

        $elsewhere = $this->codes()->issue($client['client'], $other['returnAddress'], $challenge);
        $longer = $this->codes()->issue($client['client'], $client['returnAddress'].'/elsewhere', $challenge);
        $this->app->make(ClientService::class)->remove($client['client']);
        $removed = $this->codes()->issue($this->fresh($client['client']), $client['returnAddress'], $challenge);

        $this->assertRefused(RefusalCode::ReturnAddressRefused, $elsewhere, 'redirectUri');
        $this->assertRefused(RefusalCode::ReturnAddressRefused, $longer, 'redirectUri');
        $this->assertRefused(RefusalCode::ReturnAddressRefused, $removed, 'redirectUri');
        $this->assertSame(0, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count());
    }

    public function test_a_challenge_that_is_not_made_with_s256_is_refused(): void
    {
        $session = $this->browserSignedIn($this->people->withSignIn());
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();
        // A last character of B sets bits past the digest's 256: a lax decoder reads 32 bytes from it all the same.
        foreach (['plain' => $verifier, 'padded' => $challenge.'=', 'standard alphabet' => strtr($challenge, '-_', '+/').'+', 'too short' => substr($challenge, 0, 42), 'off spelling' => substr($challenge, 0, -1).'B'] as $what => $sent) {
            $this->assertRefused(RefusalCode::InvalidArgument, $this->codes()->issue($client['client'], $client['returnAddress'], $sent), 'codeChallenge', 'A '.$what.' challenge is refused.');
        }
        $this->assertSame(0, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count());
        $this->assertInstanceOf(IssuedSignInCode::class, $this->codes()->issue($client['client'], $client['returnAddress'], $challenge), 'The S256 challenge itself is taken.');
    }

    public function test_a_role_holder_with_no_second_factor_is_told_a_set_up_is_due_and_one_with_a_factor_is_not(): void
    {
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $withNone = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($withNone);
        $this->browserSignedIn($withNone);

        $due = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertInstanceOf(IssuedSignInCode::class, $due);
        $this->assertTrue($due->secondFactorSetUpDue);

        $withFactor = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($withFactor);
        $signedIn = $this->callers->admin($withFactor);
        $this->browserSignedIn($withFactor, $signedIn['session']);

        $notDue = $this->codes()->issue($client['client'], $client['returnAddress'], $challenge);

        $this->assertInstanceOf(IssuedSignInCode::class, $notDue);
        $this->assertFalse($notDue->secondFactorSetUpDue);
    }

    /**
     * A browser signed in through the sign-in pages' own sign-in, with a session started as the pages
     * start it for a person who has no second factor, or with the session given.
     *
     * @param  Person  $person  Who signs in.
     * @param  ?SignInSession  $session  The session to sign the browser in to; a new one when null.
     */
    private function browserSignedIn(Person $person, ?SignInSession $session = null): SignInSession
    {
        $session ??= $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $request = Request::create('/signIn/password', 'POST', server: ['REMOTE_ADDR' => CallerFixture::ADDRESS]);
        $request->setLaravelSession($this->app->make(SessionManager::class)->driver());
        $this->app->make(SignIns::class)->signIn($request, $session);

        return $session;
    }

    /**
     * The service under test, as the container makes it.
     */
    private function codes(): FrontendCodes
    {
        return $this->app->make(FrontendCodes::class);
    }

    /**
     * A client read again from the database.
     *
     * @param  Client  $client  The client as the test holds it.
     */
    private function fresh(Client $client): Client
    {
        return (new Client)->newQuery()->whereKey($client->getKey())->firstOrFail();
    }

    /**
     * A verifier and its S256 challenge.
     *
     * @return array{0: string, 1: string}
     */
    private function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /**
     * Assert that an answer is a refusal of one code, naming a field where one is given.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  IssuedSignInCode|Refusal  $answer  The answer.
     * @param  ?string  $field  The field it names.
     * @param  string  $message  What the assertion says when it fails.
     */
    private function assertRefused(RefusalCode $code, IssuedSignInCode|Refusal $answer, ?string $field = null, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code, $message);
        if ($field !== null) {
            $this->assertArrayHasKey($field, $answer->fields, $message);
        }
    }
}
