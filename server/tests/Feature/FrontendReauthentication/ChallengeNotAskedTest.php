<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use Tests\Support\Challenges\ChallengeOn;

/**
 * A reauthentication is never asked the challenge (docs/design.md SEC-15): the person is signed in, so
 * while a challenge plugin is on their password answers it with no answer to a challenge.
 */
final class ChallengeNotAskedTest extends FrontendReauthenticationTestCase
{
    use ChallengeOn;

    public function test_a_signed_in_reauthentication_is_given_with_no_answer_to_a_challenge_while_a_challenge_plugin_is_on(): void
    {
        $browser = $this->browser();
        $this->turnChallengeOn();
        $reauthenticationId = (string) $this->begin($browser)->json('id');

        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);

        $this->assertNotNull($this->reauthentication($reauthenticationId)->given_at);
    }
}
