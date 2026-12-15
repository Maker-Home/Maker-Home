<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Services\SignInPages\Passwords;
use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Beginning the step after the first factor on a first-party frontend (docs/design.md SEC-2, SEC-59,
 * API-13): the ways the person has at the frontend's address, a passkey challenge for that address alone,
 * a person whose passkeys belong elsewhere told so and offered a recovery code, a link that needs no step,
 * and a step that can no longer be passed ended with `signInRanOut`; with nothing counted and nobody
 * signed in, and the answer never stored on the way.
 */
final class BeginSecondFactorStepTest extends FrontendSecondFactorStepTestCase
{
    public function test_a_sign_in_waiting_at_the_step_is_offered_the_ways_its_person_has_and_nobody_is_signed_in(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $begun = $this->begin($handle);

        $begun->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false], ApiTestCase::withoutTags($begun->json()));
        $this->assertSame('no-store', $begun->headers->get('Cache-Control'), 'The answer is not stored on the way.');
        $this->assertSame($handle, $this->handleOf($begun), 'The browser keeps its handle.');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_passkey_made_at_the_frontend_is_offered_with_a_challenge_for_the_frontends_address_alone(): void
    {
        $person = $this->people->withSignIn();
        $this->withAuthenticator($person);
        $here = $this->passkeyAt($person, $this->frontend->origin);
        $this->passkeyAt($person, null);
        $handle = $this->passwordGiven($person);

        $begun = $this->begin($handle);

        $begun->assertStatus(200);
        $this->assertSame(['passkeyOrSecurityKey', 'authenticatorCode', 'recoveryCode'], $begun->json('ways'));
        $this->assertFalse($begun->json('elsewhere'));
        $this->assertSame((string) parse_url($this->frontend->origin, PHP_URL_HOST), $begun->json('passkeyOptions.rpId'));
        $allowed = array_map(static fn (array $credential): string => (string) $credential['id'], (array) $begun->json('passkeyOptions.allowCredentials'));
        $this->assertSame([$here['device']->credentialId()], $allowed, 'Only the passkey made at the frontend is allowed.');
    }

    public function test_a_person_whose_passkeys_all_belong_to_the_servers_pages_is_offered_a_recovery_code_and_told(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $this->passkeyAt($person, null);
        $handle = $this->passwordGiven($person);

        $begun = $this->begin($handle);

        $begun->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded', 'ways' => ['recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => true], ApiTestCase::withoutTags($begun->json()));
    }

    public function test_with_no_sign_in_waiting_the_step_has_ended(): void
    {
        foreach (['a new browser' => null, 'a browser with nothing waiting' => $this->frontends->handle($this->frontend)] as $what => $handle) {
            $begun = $this->begin($handle);

            $begun->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
            $this->assertSame($handle, $begun->headers->get(FirstPartyCall::HANDLE_HEADER), "A refusal keeps the handle of a known browser, and opens none for a new one: {$what}.");
        }
    }

    public function test_a_sign_in_that_waited_too_long_is_ended_and_taken_out(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $this->travel(601)->seconds();

        $this->begin($handle)->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $this->travelBack();

        $this->begin($handle)->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
    }

    public function test_a_handle_opened_through_another_frontends_key_is_not_the_browser_that_gave_the_password(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $other = $this->frontends->make();

        $begun = $this->callOperation('POST', self::BEGIN, ['step' => 'signIn'], $other->headers($handle));

        $begun->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $this->assertNotSame($handle, $begun->headers->get(FirstPartyCall::HANDLE_HEADER), 'An unknown handle is never adopted.');
        $this->begin($handle)->assertStatus(200);
    }

    public function test_a_link_whose_person_has_a_second_factor_is_offered_the_step(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->linkOpened($made['person']);

        $begun = $this->begin($handle, 'link');

        $begun->assertStatus(200);
        $this->assertSame(['state' => 'secondFactorNeeded', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false], ApiTestCase::withoutTags($begun->json()));
    }

    public function test_a_link_whose_person_has_no_second_factor_needs_no_step(): void
    {
        $person = $this->people->withSignIn();
        $handle = $this->linkOpened($person);

        $begun = $this->begin($handle, 'link');

        $begun->assertStatus(200);
        $this->assertSame(['state' => 'newPasswordNeeded', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false], ApiTestCase::withoutTags($begun->json()));
    }

    public function test_a_link_step_with_no_link_open_has_ended(): void
    {
        $made = $this->withAuthenticator();

        $this->begin($this->passwordGiven($made['person']), 'link')->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
    }

    public function test_beginning_counts_nothing(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $sessions = DB::table('security_events')->count();

        $this->begin($handle)->assertStatus(200);
        $this->begin($handle)->assertStatus(200);

        $this->assertSame($sessions, DB::table('security_events')->count());
    }

    public function test_a_field_it_does_not_declare_and_a_step_it_does_not_know_are_refused(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $extra = $this->callOperation('POST', self::BEGIN, ['step' => 'signIn', 'person' => 'someone'], $this->frontend->headers($handle));
        $unknown = $this->callOperation('POST', self::BEGIN, ['step' => 'reauthentication'], $this->frontend->headers($handle));

        $extra->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('person', (array) $extra->json('error.fields'));
        $unknown->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('step', (array) $unknown->json('error.fields'));
    }

    public function test_a_persons_token_sent_beside_the_key_is_refused_before_anything_is_read(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $signedIn = $this->callers->signedIn();

        $begun = $this->callOperation('POST', self::BEGIN, ['step' => 'signIn'], $this->frontend->headers($handle, $signedIn['headers']));

        $begun->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['Authorization'], array_keys((array) $begun->json('error.fields')));
    }
}
