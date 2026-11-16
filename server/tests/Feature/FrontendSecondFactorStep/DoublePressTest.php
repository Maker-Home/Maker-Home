<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignIn\IssuedSignInCode;
use Illuminate\Support\Facades\DB;

/**
 * A double press is one press (docs/design.md R96, R128): the same right answer sent twice under the
 * handle it was first sent with, the first answer having given the browser a new handle, is the first
 * answer: the second is signed in to the sign-in session the first started, under a handle of its own,
 * and nothing is checked, counted or started again. The old handle with another answer signs nobody in,
 * ends the note and is counted, so the right answer sent after it signs nobody in either.
 */
final class DoublePressTest extends FrontendSecondFactorStepTestCase
{
    public function test_the_same_answer_sent_twice_under_the_old_handle_is_one_answer(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $code = $this->nextCode($made['secret']);
        $first = $this->answer($handle, 'authenticatorCode', $code);
        $first->assertStatus(200)->assertJsonPath('state', 'signedIn');

        $second = $this->answer($handle, 'authenticatorCode', $code);

        $second->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertNotSame($handle, $this->handleOf($second), 'The old handle is never adopted.');
        $this->assertCount(1, $this->sessionsOf($made['person']), 'Nothing was started a second time.');
        foreach ([$this->handleOf($first), $this->handleOf($second)] as $signedIn) {
            $this->assertInstanceOf(IssuedSignInCode::class, $this->codeFor($signedIn), 'Both browsers\' answers are signed in to the one session.');
        }
    }

    public function test_under_the_old_handle_another_answer_signs_nobody_in_ends_the_note_and_is_counted(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $code = $this->nextCode($made['secret']);
        $this->answer($handle, 'authenticatorCode', $code)->assertStatus(200);
        $bad = (int) DB::table('security_events')->where('type', 'badCredential')->sum('count');

        $other = $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']));
        $right = $this->answer($handle, 'authenticatorCode', $code);

        $other->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $right->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $this->assertSame($bad + 1, (int) DB::table('security_events')->where('type', 'badCredential')->sum('count'), 'The other answer is counted, though the call was refused.');
        $this->assertCount(1, $this->sessionsOf($made['person']));
        $this->assertNull($right->headers->get(FirstPartyCall::HANDLE_HEADER), 'The refused press opens no browser that could be given a code.');
    }
}
