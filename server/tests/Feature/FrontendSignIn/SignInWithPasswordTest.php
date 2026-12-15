<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\KeyOnlyCallerIdentifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Sessions\SessionTaught;

/**
 * Signing a browser in with a password through a first-party frontend (docs/design.md API-13, API-14,
 * SEC-2, SEC-16): a right password signs in the browser the handle names under a new handle, and the code
 * it is then given is exchanged for a token that names that sign-in; a person with a second factor is asked
 * for it and nothing is signed in; a field the operation does not declare is refused; nothing is answered
 * that may be stored; and a call that comes through no marked key is refused before any password is read.
 */
final class SignInWithPasswordTest extends FrontendSignInTestCase
{
    public function test_a_right_password_signs_the_browser_in_and_its_code_is_exchanged_for_a_token_naming_that_sign_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $before = $this->newHandle();

        $response = $this->signIn($this->addressOf($person), handle: $before);

        $response->assertStatus(200)->assertExactJson(['state' => 'signedIn']);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $handle = $this->handleOf($response);
        $this->assertNotSame($before, $handle, 'A sign-in gives the browser a new handle.');
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->provenAt(SignInFactor::Password));
        $asked = $this->askCode($handle);
        $asked['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
        $token = $this->exchange((string) $asked['response']->json('code'), $asked['verifier']);
        $token->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$token->json('access_token')])
            ->assertStatus(200)
            ->assertJsonPath('person.id', $person->public_id)
            ->assertJsonPath('signInSessionId', $sessions[0]->public_id)
            ->assertJsonPath('clientId', $this->frontend->client->public_id);
    }

    public function test_a_person_with_a_second_factor_is_asked_for_it_and_nothing_is_signed_in(): void
    {
        $made = $this->withAuthenticator();

        $response = $this->signIn($this->addressOf($made['person']));

        $response->assertStatus(200)->assertExactJson(['state' => 'secondFactorNeeded']);
        $this->assertSame([], $this->openSessionsOf($made['person']));
    }

    public function test_a_role_holder_with_no_second_factor_is_signed_in_and_told_a_set_up_is_due(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);
        $signedIn = $this->signedIn($person);

        $this->askCode($signedIn['handle'])['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', true);
    }

    public function test_a_person_who_teaches_a_class_with_no_second_factor_is_told_a_set_up_is_due(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SessionTaught::class)->by($person);
        $signedIn = $this->signedIn($person);

        $this->askCode($signedIn['handle'])['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', true);
    }

    public function test_the_host_of_an_event_nobody_registers_for_here_with_no_second_factor_is_told_no_set_up_is_due(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SessionTaught::class)->hostedWithoutRegistration($person);
        $signedIn = $this->signedIn($person);

        $this->askCode($signedIn['handle'])['response']->assertStatus(200)->assertJsonPath('secondFactorSetUpDue', false);
    }

    public function test_a_field_the_operation_does_not_declare_is_refused_and_signs_nobody_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->hasher->checks = 0;

        $response = $this->callOperation('POST', self::PASSWORDS, ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'remember' => true], $this->through());

        $response->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['remember'], array_keys((array) $response->json('error.fields')));
        $this->assertSame(0, $this->hasher->checks, 'No password is checked.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_call_through_a_key_without_the_mark_is_refused_before_a_password_is_read(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $unmarked = $this->app->make(IntegrationKeyService::class)
            ->make('Unmarked '.Str::random(6), [Permission::SystemCallerAddressState], null, null, $this->people->person()->publicId());
        $this->hasher->checks = 0;
        $sessions = DB::table('laravel_sessions')->count();

        $response = $this->signIn($this->addressOf($person), more: [KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text()]);

        $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
        $this->assertSame(0, $this->hasher->checks);
        $this->assertSame($sessions, DB::table('laravel_sessions')->count(), 'No browser\'s session is opened.');
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_signing_in_again_from_a_signed_in_browser_ends_the_sign_in_it_held(): void
    {
        $first = $this->signedIn();
        $other = $this->people->withSignIn();
        $this->givePassword($other);

        $again = $this->signIn($this->addressOf($other), handle: $first['handle']);

        $again->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertNotNull($this->stored($first['session'])->ended_at, 'The sign-in the browser held ends.');
        $this->assertCount(1, $this->openSessionsOf($other));
    }
}
