<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use App\Contracts\Permissions\SystemAdmins;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SecondFactorPages\SecondPress;
use Tests\Support\Sessions\SessionTaught;

/**
 * The second factor given again on a first-party frontend (docs/design.md SEC-21, SEC-2, R127, R128,
 * R270): a role holder whose powers paused begins the step, is asked the ways they can give it at the
 * frontend's address, gives one, and the powers come back on the session the token names. A role holder
 * with no second factor is told a set-up is due; anyone else with none is refused, having nothing to give.
 */
final class SecondFactorAgainTest extends AgainTestCase
{
    public function test_powers_paused_come_back_when_the_code_is_given_again_and_the_browser_keeps_its_handle(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
        $this->idleUntilPowersPause();
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $begun = $this->begin($browser);
        $given = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->nextCode($browser['secret'])]);

        $begun->assertStatus(200)->assertExactJson(['state' => 'ask', 'ways' => ['authenticatorCode', 'recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $given->assertStatus(204);
        $this->assertSame($browser['handle'], $this->handleOf($given), 'A factor given again gives the browser no new handle.');
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
        $this->assertCount(1, $this->openSessionsOf($browser['person']), 'The session the token names was proven; none was started.');
    }

    public function test_a_recovery_code_brings_the_powers_back_and_is_used_up(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $code = $browser['recoveryCodes'][0];

        $this->give($browser, ['way' => 'recoveryCode', 'answer' => $code])->assertStatus(204);
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
        $this->idleUntilPowersPause();
        $this->give($browser, ['way' => 'recoveryCode', 'answer' => $code])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403);
    }

    public function test_a_wrong_code_is_malformed_naming_the_answer_and_brings_nothing_back(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        $wrong = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->wrongCode($browser['secret'])]);
        $wrongRecovery = $this->give($browser, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa']);

        $wrong->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $wrong->json('error.fields')));
        $wrongRecovery->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $wrongRecovery->json('error.fields')));
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403);
    }

    public function test_a_wrong_guess_stays_counted_when_the_call_is_refused_so_past_the_free_ones_a_right_answer_waits(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->wrongCode($browser['secret'])])->assertStatus(400);
        $this->give($browser, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa'])->assertStatus(400);
        $waits = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->nextCode($browser['secret'])]);

        $waits->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertStringContainsString('Too many failed attempts', (string) $waits->json('error.message'));
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403);
    }

    public function test_a_wait_after_too_many_wrong_answers_says_its_seconds_and_a_right_answer_is_given_once_they_are_past(): void
    {
        $this->freezeTime();
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        $this->give($browser, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa'])->assertStatus(400);
        $claims = $this->give($browser, ['way' => 'recoveryCode', 'answer' => 'aaaaa-aaaaa-aaaaa-aaaaa']);
        $waits = $this->give($browser, ['way' => 'recoveryCode', 'answer' => $browser['recoveryCodes'][0]]);
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS + 1)->seconds();
        $given = $this->give($browser, ['way' => 'recoveryCode', 'answer' => $browser['recoveryCodes'][0]]);

        $claims->assertStatus(400);
        $this->assertNull($claims->headers->get('Retry-After'), 'A wrong answer that was checked carries no wait.');
        $waits->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame((string) WrongAnswers::FIRST_WAIT_SECONDS, $waits->headers->get('Retry-After'));
        $given->assertStatus(204);
    }

    public function test_a_right_answer_sent_twice_within_seconds_is_one_answer(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $code = $this->nextCode($browser['secret']);

        $first = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $code]);
        $second = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $code]);

        $first->assertStatus(204);
        $second->assertStatus(204);
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
    }

    public function test_a_role_holder_with_no_second_factor_is_told_a_set_up_is_due(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);
        $browser = $this->signedInAs($person, secondFactor: false);

        $this->begin($browser)->assertStatus(200)->assertExactJson(['state' => 'setUpDue', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false]);
    }

    public function test_a_person_who_teaches_a_class_and_holds_no_role_with_no_second_factor_is_told_a_set_up_is_due(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SessionTaught::class)->by($person);
        $browser = $this->signedInAs($person, secondFactor: false);

        $this->begin($browser)->assertStatus(200)->assertExactJson(['state' => 'setUpDue', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false]);
    }

    public function test_a_person_who_holds_no_role_and_has_no_second_factor_has_nothing_to_give(): void
    {
        $browser = $this->signedInAs($this->people->withSignIn(), secondFactor: false);

        $this->begin($browser)->assertStatus(409)->assertJsonPath('error.code', 'noSecondFactor')
            ->assertJsonPath('error.message', 'You have no second factor set up, and none of your permissions needs one.');
    }

    public function test_a_passkey_of_the_frontends_address_is_offered_with_its_challenge_and_its_answer_brings_the_powers_back(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);
        $device = $this->passkeyAt($person, $this->frontend->origin);
        $browser = $this->signedInAs($person);
        $this->idleUntilPowersPause();

        $begun = $this->begin($browser);

        $begun->assertStatus(200)->assertJsonPath('state', 'ask')->assertJsonPath('elsewhere', false);
        $this->assertContains('passkeyOrSecurityKey', (array) $begun->json('ways'));
        $options = (array) $begun->json('passkeyOptions');
        $this->assertSame((string) parse_url($this->frontend->origin, PHP_URL_HOST), $options['rpId'] ?? null, 'The challenge is for the frontend\'s address.');
        $this->give($browser, ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($options)])->assertStatus(204);
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(200);
    }

    public function test_a_passkey_answer_with_no_challenge_begun_is_malformed_and_a_challenge_answers_once(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($person);
        $device = $this->passkeyAt($person, $this->frontend->origin);
        $browser = $this->signedInAs($person);
        $this->idleUntilPowersPause();
        $options = (array) $this->begin($browser)->json('passkeyOptions');
        $unbegun = $this->signedInAs($person);

        $first = $this->give($browser, ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($options)]);
        $this->travel(SecondPress::SECONDS + 1)->seconds();
        $again = $this->give($browser, ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($options)]);
        $elsewhere = $this->give($unbegun, ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($options)]);

        $first->assertStatus(204);
        foreach (['the challenge, answered once' => $again, 'a browser that began none' => $elsewhere] as $what => $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['answer'], array_keys((array) $refused->json('error.fields')), $what);
        }
    }

    public function test_a_person_whose_passkeys_all_belong_to_another_address_is_told_and_offered_a_recovery_code(): void
    {
        $person = $this->people->withSignIn();
        $this->passkeyAt($person, $this->serverOrigin());
        $browser = $this->signedInAs($person, secondFactor: false);

        $this->begin($browser)->assertStatus(200)->assertExactJson(['state' => 'ask', 'ways' => ['recoveryCode'], 'passkeyOptions' => null, 'elsewhere' => true]);
    }

    public function test_a_link_is_not_a_way_here_and_a_password_from_anyone_but_the_sample_admin_is_not_found(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        $link = $this->give($browser, ['way' => 'emailedLink', 'answer' => 'anything']);
        $password = $this->give($browser, ['way' => 'password', 'answer' => 'a sample password long enough']);
        $long = $this->give($browser, ['way' => 'password', 'answer' => str_repeat('p', 1001)]);

        $link->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['way'], array_keys((array) $link->json('error.fields')));
        $password->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $long->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $long->json('error.fields')));
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403);
    }
}
