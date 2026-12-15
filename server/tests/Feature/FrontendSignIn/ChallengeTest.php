<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Enums\Integrations\ChallengeForm;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Challenges\SentChallengeAnswer;
use Illuminate\Support\Facades\DB;
use Tests\Support\Challenges\ChallengeOn;
use Tests\Support\CheckoutGuard\TestChallengePlugin;

/**
 * The challenge on a first-party frontend's sign-in (docs/design.md SEC-15, API-13): while a challenge
 * plugin is on, the frontend reads a challenge for the form `signIn` through its key, and a password is
 * refused `challengeNeeded` without a passing answer, unchecked and uncounted; an answer drawn on a
 * checkout does not pass; one that cannot be judged refuses the sign-in `unavailable` and is written as a
 * security event of its own type. With no challenge plugin on, nothing is asked and no challenge is read.
 */
final class ChallengeTest extends FrontendSignInTestCase
{
    use ChallengeOn;

    private const string CHALLENGE = '/api/v1/frontendSignIns/challenge';

    public function test_the_challenge_is_read_through_the_frontends_key_for_the_form_sign_in_and_is_refused_while_no_plugin_is_on(): void
    {
        $this->callOperation('GET', self::CHALLENGE, headers: $this->through())->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signIn($this->addressOf($person))->assertStatus(200)->assertJsonPath('state', 'signedIn');

        $this->turnChallengeOn();
        $read = $this->callOperation('GET', self::CHALLENGE, headers: $this->through());

        $read->assertStatus(200)->assertJsonPath('parameters.form', 'signIn');
        $this->assertStringNotContainsString('.', (string) $read->json('challengeId'));
        $this->assertSame($this->browserAddress, TestChallengePlugin::$lastAddress, 'It is issued for the address the frontend states for the visitor.');
        $this->callOperation('GET', self::CHALLENGE)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_password_is_refused_unchecked_without_a_passing_answer_for_the_form_sign_in_and_checked_with_one(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->turnChallengeOn();
        $this->hasher->checks = 0;

        $none = $this->signIn($this->addressOf($person));
        $forCheckout = $this->callOperation('POST', self::PASSWORDS, ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'challengeAnswer' => $this->passingChallengeAnswer(ChallengeForm::Checkout)], $this->through());

        foreach ([$none, $forCheckout] as $refused) {
            $refused->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
            $this->assertSame(['challengeAnswer'], array_keys((array) $refused->json('error.fields')));
        }
        $this->assertSame(0, $this->hasher->checks, 'No password is checked or counted without a passing answer.');
        $this->assertSame([], $this->openSessionsOf($person));

        $read = $this->callOperation('GET', self::CHALLENGE, headers: $this->through())->assertStatus(200);
        $answer = $this->passingAnswerTo((string) $read->json('challengeId'));
        $this->callOperation('POST', self::PASSWORDS, ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'challengeAnswer' => $answer], $this->through())
            ->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_an_answer_that_cannot_be_judged_refuses_the_sign_in_and_is_one_security_event_a_minute(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->turnChallengeOn();
        $answer = $this->passingChallengeAnswer();
        TestChallengePlugin::$refusing = true;
        $this->freezeTime();
        $minute = now()->utc()->startOfMinute()->addMinute();

        foreach ([1, 2] as $try) {
            $this->callOperation('POST', self::PASSWORDS, ['address' => $this->addressOf($person), 'password' => self::PASSWORD, 'challengeAnswer' => $answer], $this->through())
                ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        }

        $this->assertSame([1], DB::table('security_events')->where('type', SecurityEventType::ChallengeNotChecked->value)->where('subject', 'signIn')->where('window_ends_at', $minute)->pluck('count')->all());
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame(0, DB::table('security_events')->where('subject', 'like', '%'.TestChallengePlugin::passingResponse('').'%')->count(), 'The answer is written nowhere.');
    }

    /**
     * The passing answer to a challenge the operation gave.
     *
     * @param  string  $challengeId  The challenge's id, as given.
     */
    private function passingAnswerTo(string $challengeId): string
    {
        $read = SentChallengeAnswer::read($challengeId.'.x');
        $this->assertNotNull($read);

        return $challengeId.'.'.TestChallengePlugin::passingResponse($read->challengeId);
    }
}
