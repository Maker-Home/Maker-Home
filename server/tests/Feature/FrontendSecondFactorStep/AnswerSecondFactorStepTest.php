<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignInPages\Passwords;
use App\Support\Refusal;
use App\Support\SignIn\IssuedSignInCode;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Answering the step after the first factor on a first-party frontend (docs/design.md SEC-2, SEC-20,
 * API-13, R97): a right code, recovery code or passkey of the frontend's address signs the browser in
 * with both factors under a new handle; a wrong one is `invalidArgument` naming `answer` and stays counted,
 * since the operation keeps its own transactions; a link's step keeps the factor for the link and signs
 * nobody in; a step that can no longer be passed is `signInRanOut`.
 */
final class AnswerSecondFactorStepTest extends FrontendSecondFactorStepTestCase
{
    public function test_a_right_code_signs_the_browser_in_with_both_factors_under_a_new_handle(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $answered = $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']));

        $answered->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($answered->json()));
        $this->assertSame('no-store', $answered->headers->get('Cache-Control'));
        $signedIn = $this->handleOf($answered);
        $this->assertNotSame($handle, $signedIn, 'A sign-in gives the browser a new handle.');
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->password_proven_at);
        $this->assertNotNull($sessions[0]->authenticator_code_proven_at);
        $this->assertInstanceOf(IssuedSignInCode::class, $this->codeFor($signedIn), 'The browser now gets its code.');
    }

    public function test_a_wrong_code_is_malformed_naming_the_answer_and_leaves_the_sign_in_waiting(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $answered = $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']));

        $answered->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $answered->json('error.fields')));
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->assertSame($handle, $this->handleOf($answered));
        $this->assertSame(200, $this->begin($handle)->getStatusCode(), 'The sign-in still waits.');
        $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']))->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_a_wrong_answer_is_refused_in_the_words_of_the_way_it_was_given(): void
    {
        $made = $this->withAuthenticator();
        $this->passkeyAt($made['person'], $this->frontend->origin);
        $handle = $this->passwordGiven($made['person']);
        $this->begin($handle)->assertStatus(200);

        $code = $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']));
        $recovery = $this->answer($handle, 'recoveryCode', 'not-a-recovery-code');
        $passkey = $this->answer($handle, 'passkeyOrSecurityKey', '{"answer":"to no challenge of ours"}');

        foreach ([$code, $recovery, $passkey] as $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['answer'], array_keys((array) $refused->json('error.fields')));
        }
        $this->assertSame('That code is not right, or was used already. Type the code your app shows now.', $code->json('error.fields.answer'));
        $this->assertSame('That recovery code is not right, or was used already.', $recovery->json('error.fields.answer'));
        $this->assertSame(SecondFactorCheckService::DRAW_AGAIN, $passkey->json('error.fields.answer'));
    }

    public function test_each_wrong_answer_stays_counted_though_refused_so_too_many_are_held_over_the_limit(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $last = $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']));
        for ($guess = 1; $guess < 12 && $last->getStatusCode() !== 429; $guess++) {
            $last = $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']));
        }

        $last->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']))->assertStatus(429);
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_wait_after_too_many_wrong_answers_says_its_seconds_and_a_right_answer_passes_once_they_are_past(): void
    {
        $this->freezeTime();
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $last = $this->answer($handle, 'recoveryCode', 'not-a-recovery-code');
        for ($guess = 1; $guess < 12 && $last->getStatusCode() !== 429; $guess++) {
            $last = $this->answer($handle, 'recoveryCode', 'not-a-recovery-code');
        }
        $last->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame((string) WrongAnswers::FIRST_WAIT_SECONDS, $last->headers->get('Retry-After'), 'The first wait is a minute, and the answer says so in seconds.');
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS - 1)->seconds();
        $still = $this->answer($handle, 'recoveryCode', $made['recoveryCodes'][0]);
        $this->travel(2)->seconds();
        $passed = $this->answer($handle, 'recoveryCode', $made['recoveryCodes'][0]);

        $still->assertStatus(429);
        $this->assertSame('1', $still->headers->get('Retry-After'), 'The seconds are what is left of the wait.');
        $passed->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_a_wrong_answer_that_was_checked_carries_no_wait(): void
    {
        $made = $this->withAuthenticator();

        $wrong = $this->answer($this->passwordGiven($made['person']), 'recoveryCode', 'not-a-recovery-code');

        $wrong->assertStatus(400);
        $this->assertNull($wrong->headers->get('Retry-After'));
    }

    public function test_a_right_recovery_code_signs_the_browser_in_and_is_used_up(): void
    {
        $made = $this->withAuthenticator();
        $code = $made['recoveryCodes'][0];

        $this->answer($this->passwordGiven($made['person']), 'recoveryCode', $code)->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->answer($this->passwordGiven($made['person']), 'recoveryCode', $code)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    public function test_a_passkey_made_at_the_frontend_answers_the_challenge_the_step_began_with(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $key = $this->passkeyAt($person, $this->frontend->origin);
        $handle = $this->passwordGiven($person);
        $options = (array) $this->begin($handle)->json('passkeyOptions');

        $answered = $this->answer($handle, 'passkeyOrSecurityKey', $key['device']->answer($options));

        $answered->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $sessions = $this->sessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->passkey_proven_at);
    }

    public function test_a_passkey_challenge_is_good_for_one_answer_and_a_passkey_of_another_address_answers_none(): void
    {
        $person = $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $key = $this->passkeyAt($person, $this->frontend->origin);
        $handle = $this->passwordGiven($person);
        $options = (array) $this->begin($handle)->json('passkeyOptions');
        $stranger = new SoftwareAuthenticator($this->frontend->origin);

        $wrong = $this->answer($handle, 'passkeyOrSecurityKey', $stranger->answer($options));
        $taken = $this->answer($handle, 'passkeyOrSecurityKey', $key['device']->answer($options));

        $wrong->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $wrong->json('error.fields')));
        $taken->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame([], $this->sessionsOf($person), 'The challenge was taken by the first answer.');
        $again = (array) $this->begin($handle)->json('passkeyOptions');
        $this->answer($handle, 'passkeyOrSecurityKey', $key['device']->answer($again))->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_at_a_links_step_a_right_code_is_kept_for_the_link_and_signs_nobody_in(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->linkOpened($made['person']);
        $links = DB::table('sign_in_links')->whereNotNull('used_at')->count();

        $answered = $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']), 'link');

        $answered->assertStatus(200);
        $this->assertSame(['state' => 'newPasswordNeeded'], ApiTestCase::withoutTags($answered->json()));
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->assertSame($links, DB::table('sign_in_links')->whereNotNull('used_at')->count(), 'The link stays unused until the password is set.');
        $this->assertInstanceOf(Refusal::class, $this->codeFor($this->handleOf($answered)));
        $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']), 'link')->assertStatus(200)->assertJsonPath('state', 'newPasswordNeeded');
    }

    public function test_a_sign_in_that_waited_too_long_is_ended(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $this->travel(601)->seconds();

        $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']))->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');

        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_password_or_a_link_is_not_a_way_to_answer_the_step(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        foreach (['password' => self::PASSWORD, 'emailedLink' => 'anything'] as $way => $answer) {
            $answered = $this->answer($handle, $way, $answer);

            $answered->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['way'], array_keys((array) $answered->json('error.fields')), $way);
        }
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_field_it_does_not_declare_is_refused_and_nothing_is_checked(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $code = $this->nextCode($made['secret']);

        $answered = $this->callOperation('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => $code, 'personId' => 'someone'], $this->frontend->headers($handle));

        $answered->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertArrayHasKey('personId', (array) $answered->json('error.fields'));
        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->answer($handle, 'authenticatorCode', $code)->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }
}
