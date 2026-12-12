<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use Tests\ApiTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * A wrong answer to a reauthentication is told in the words of the way it came (docs/design.md SEC-59, R274):
 * the person chose the way, so naming it tells nobody anything. Each is `invalidArgument` naming `answer`, and
 * the words a person reads under that field say which way was wrong: a code, a recovery code or a passkey.
 */
final class WrongAnswerWordsTest extends FrontendReauthenticationTestCase
{
    public function test_a_wrong_code_a_wrong_recovery_code_and_a_wrong_passkey_each_keep_their_own_words(): void
    {
        $browser = $this->browser(secondFactor: true);
        $this->passkeyAt($browser['person'], $this->frontend->origin);
        $this->recoveryCodes($browser['person']);
        $begun = $this->begin($browser);
        $reauthenticationId = (string) $begun->json('id');
        $stranger = new SoftwareAuthenticator($this->frontend->origin);
        $answers = [
            'authenticatorCode' => '000000',
            'recoveryCode' => 'zzzzz-yyyyy-xxxxx-wwwww',
            'passkeyOrSecurityKey' => $stranger->answer((array) $begun->json('passkeyOptions')),
        ];
        $words = [
            'authenticatorCode' => 'That code is not right, or was used already. Type the code your app shows now.',
            'recoveryCode' => 'That recovery code is not right, or was used already.',
            'passkeyOrSecurityKey' => 'That did not work. Try your passkey again.',
        ];

        foreach ($answers as $way => $answer) {
            $refused = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => $way, 'answer' => $answer]);

            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['answer' => $words[$way]], ApiTestCase::withoutTags((array) $refused->json('error.fields')), $way);
        }
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
    }
}
