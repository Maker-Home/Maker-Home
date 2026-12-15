<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use Tests\ApiTestCase;
use Tests\Support\Challenges\ChallengeOn;

/**
 * The challenge on the second factor's step of a first-party frontend's sign-in (docs/design.md SEC-15,
 * API-13): while a challenge plugin is on, an answer is refused `challengeNeeded` without a passing answer
 * to the challenge, neither checked nor counted, and the sign-in waits; with one it signs the browser in.
 */
final class ChallengeTest extends FrontendSecondFactorStepTestCase
{
    use ChallengeOn;

    public function test_an_answer_to_the_step_is_checked_only_with_a_passing_answer_to_the_challenge(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $this->turnChallengeOn();

        $refused = $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']));

        $refused->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
        $this->assertSame(['challengeAnswer'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame([], $this->sessionsOf($made['person']), 'Nobody is signed in.');
        $answered = $this->callOperation('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => $this->nextCode($made['secret']), 'challengeAnswer' => $this->passingChallengeAnswer()], $this->frontend->headers($handle));
        $answered->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($answered->json()));
    }
}
