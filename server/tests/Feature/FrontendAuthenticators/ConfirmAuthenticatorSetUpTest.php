<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInFactor;
use App\Models\SecondFactor\Authenticator;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SignIn\ReauthenticationSwitch;

/**
 * beginAuthenticatorSetUp and confirmAuthenticatorSetUp (docs/design.md SEC-2, SEC-59, R97, D170): a
 * person begins setting up an app with a reauthentication, the secret waits in their browser's session for
 * that sign-in session, and the app's first code stores it, proves the second factor in the session and
 * answers the new recovery codes once. A wrong code is counted before it is checked and the count stands
 * when the call is refused. A set-up that does not wait under the id named is not found, its code never
 * checked or counted.
 */
final class ConfirmAuthenticatorSetUpTest extends FrontendAuthenticatorsTestCase
{
    public function test_a_set_up_begun_and_confirmed_stores_the_app_proves_it_and_answers_the_codes_once(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];

        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);

        $begun->assertStatus(200);
        $secret = (string) $begun->json('secret');
        $this->assertMatchesRegularExpression('/^([A-Z2-7]{4} ){7}[A-Z2-7]{4}$/', $secret);
        $this->assertStringStartsWith('<svg ', (string) $begun->json('qrCode'));
        $this->assertSame([], $this->factors->authenticatorsOf($person), 'Nothing is stored until the first code.');

        $confirmed = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => ' Phone ', 'code' => $this->codeFor($secret)]);

        $confirmed->assertStatus(201)->assertJsonPath('authenticator.name', 'Phone');
        $this->assertSame([$confirmed->json('authenticator.id')], array_map(static fn (Authenticator $app): string => $app->public_id, $this->factors->authenticatorsOf($person)));
        $codes = (array) $confirmed->json('recoveryCodes');
        $this->assertCount(10, $codes);
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($person));
        $this->assertTrue($this->factors->useRecoveryCode($person, (string) $codes[0]), 'The codes answered are the person\'s.');
        $this->assertNotNull($this->stored($as['session'])->provenAt(SignInFactor::AuthenticatorCode), 'The first code proves the second factor in the session.');
        $this->assertStringNotContainsString(str_replace(' ', '', $secret), $this->sessionHeld($as['handle']), 'The secret leaves the browser\'s session.');

        $again = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => '000000']);

        $again->assertStatus(201)->assertJsonPath('authenticator.id', $confirmed->json('authenticator.id'));
        $this->assertSame([], $again->json('recoveryCodes'), 'The same confirm sent again is answered with the app, and the codes are answered once.');
        $this->assertCount(1, $this->factors->authenticatorsOf($person), 'The set-up is confirmed once.');
        $this->assertSame(9, $this->factors->unusedRecoveryCodes($person), 'The person\'s codes are not replaced again.');
    }

    public function test_once_the_time_a_set_up_waits_is_past_a_confirm_sent_again_is_not_found(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $setUpId = $begun->json('setUpId');
        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $setUpId, 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))])->assertStatus(201);
        $this->travel(601)->seconds();

        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $setUpId, 'name' => 'Phone', 'code' => '000000'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_confirm_pressed_twice_is_answered_as_the_first_with_the_same_app_and_no_new_codes(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $body = ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))];

        $first = $this->as('POST', $this->of($person, 'authenticators'), $as, $body);
        $codes = (array) $first->json('recoveryCodes');
        $again = $this->as('POST', $this->of($person, 'authenticators'), $as, $body);
        $otherBrowser = ['handle' => $this->frontends->signedInHandle($this->frontend, $as['session'])] + $as;
        $elsewhere = $this->as('POST', $this->of($person, 'authenticators'), $otherBrowser, $body);

        $first->assertStatus(201);
        $again->assertStatus(201)->assertJsonPath('authenticator.id', $first->json('authenticator.id'))->assertJsonPath('recoveryCodes', []);
        $this->assertCount(1, $this->factors->authenticatorsOf($person), 'The second press stores nothing.');
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($person), 'The second press makes no new codes.');
        $this->assertTrue($this->factors->useRecoveryCode($person, (string) $codes[0]), 'The codes the first press answered still stand.');
        $elsewhere->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_beginning_asks_a_reauthentication_each_time_and_keeps_nothing_without_one(): void
    {
        $as = $this->signedIn();
        $this->reauthentications->given = false;

        $this->as('POST', $this->of($as['person'], 'authenticatorSetUps'), $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->as('POST', $this->of($as['person'], 'authenticators'), $as, ['setUpId' => str_repeat('a', 32), 'name' => 'Phone', 'code' => '123456'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_wrong_code_is_malformed_leaves_the_set_up_waiting_and_its_count_stands(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $wrong = $this->codeFor((string) $begun->json('secret')) === '000000' ? '111111' : '000000';

        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $wrong])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $wrong])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $held = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))]);

        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame([], $this->factors->authenticatorsOf($person), 'The wrong codes were counted though each call was refused: the right one waits.');
    }

    public function test_a_wait_after_too_many_wrong_codes_says_its_seconds(): void
    {
        $this->freezeTime();
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $right = $this->codeFor((string) $begun->json('secret'));
        $wrong = $right === '000000' ? '111111' : '000000';
        $body = ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone'];

        $first = $this->as('POST', $this->of($person, 'authenticators'), $as, [...$body, 'code' => $wrong]);
        $this->as('POST', $this->of($person, 'authenticators'), $as, [...$body, 'code' => $wrong]);
        $this->travel(10)->seconds();
        $held = $this->as('POST', $this->of($person, 'authenticators'), $as, [...$body, 'code' => $right]);

        $first->assertStatus(400);
        $this->assertNull($first->headers->get('Retry-After'), 'A wrong code that was checked carries no wait.');
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame((string) (WrongAnswers::FIRST_WAIT_SECONDS - 10), $held->headers->get('Retry-After'), 'The seconds are what is left of the wait.');
    }

    public function test_a_set_up_that_does_not_wait_under_the_id_named_is_not_found_and_its_code_is_not_counted(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $first = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $second = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);

        foreach ([1, 2] as $press) {
            $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $first->json('setUpId'), 'name' => 'Phone', 'code' => '000000'])
                ->assertStatus(404)->assertJsonPath('error.code', 'notFound')->assertJsonPath('error.message', 'A newer set-up, begun in another tab or window, replaced that one. Continue with this one.');
        }

        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $second->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $second->json('secret'))])
            ->assertStatus(201);
    }

    public function test_a_set_up_begun_without_a_second_factor_is_not_found_once_the_person_has_one(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $elsewhere = $this->factors->newAuthenticator($person)->secret;
        $this->factors->setUpAuthenticator($person, 'Tablet', $elsewhere, $this->codes->getCurrentOtp($elsewhere));

        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(['Tablet'], array_map(static fn (Authenticator $app): string => $app->name, $this->factors->authenticatorsOf($person)));
        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))])
            ->assertStatus(404);
    }

    public function test_while_no_reauthentication_is_asked_a_set_up_begun_without_a_second_factor_is_still_not_found_once_the_person_has_one(): void
    {
        config([ReauthenticationSwitch::KEY => false]);
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $elsewhere = $this->factors->newAuthenticator($person)->secret;
        $this->factors->setUpAuthenticator($person, 'Tablet', $elsewhere, $this->codes->getCurrentOtp($elsewhere));

        $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame(['Tablet'], array_map(static fn (Authenticator $app): string => $app->name, $this->factors->authenticatorsOf($person)));
    }

    public function test_another_persons_id_is_refused_as_an_id_of_nobody_and_their_set_up_is_left_waiting(): void
    {
        $theirs = $this->signedIn(secondFactor: false);
        $mine = $this->signedIn(secondFactor: false);
        $begun = $this->as('POST', $this->of($theirs['person'], 'authenticatorSetUps'), $theirs);
        $body = ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))];

        $this->as('POST', $this->of($theirs['person'], 'authenticatorSetUps'), $mine)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $refused = $this->as('POST', $this->of($theirs['person'], 'authenticators'), $mine, $body)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->as('POST', '/people/'.$this->ids->next()->value.'/authenticators', $mine, $body)->assertStatus(403);
        $this->assertSame($nobody->getContent(), $refused->getContent());

        $this->assertSame([], $this->factors->authenticatorsOf($theirs['person']));
        $this->assertSame([], $this->factors->authenticatorsOf($mine['person']));
        $this->as('POST', $this->of($theirs['person'], 'authenticators'), $theirs, $body)->assertStatus(201);
    }

    public function test_a_field_neither_declares_is_refused(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $begun = $this->as('POST', $this->of($as['person'], 'authenticatorSetUps'), $as, ['name' => 'Phone']);
        $begun->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $begun = $this->as('POST', $this->of($as['person'], 'authenticatorSetUps'), $as);

        $this->as('POST', $this->of($as['person'], 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret')), 'secret' => 'AAAA'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['secret']]]);

        $this->assertSame([], $this->factors->authenticatorsOf($as['person']));
    }

    public function test_the_set_up_is_announced_and_each_answer_is_not_to_be_stored(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $begun = $this->as('POST', $this->of($as['person'], 'authenticatorSetUps'), $as);
        $confirmed = $this->as('POST', $this->of($as['person'], 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))]);

        foreach ([$begun, $confirmed] as $response) {
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        }
        $this->assertContains(['personId' => $as['person']->public_id, 'factor' => 'authenticatorCode'], $this->announced(HookName::SecondFactorSetUp));
    }
}
