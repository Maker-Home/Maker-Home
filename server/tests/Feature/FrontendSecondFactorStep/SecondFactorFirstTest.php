<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Enums\Catalogue\RefusalCode;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Refusal;
use App\Support\SignIn\IssuedSignInCode;
use Illuminate\Support\Facades\DB;

/**
 * Nothing is issued before the second factor is given (docs/design.md SEC-2, API-13, API-14): after a
 * right password the browser's session holds only a sign-in in progress, and every way round the step
 * leaves the browser with no sign-in session and no one-time code. Only the right answer, to the step of
 * the sign-in, in the browser that gave the password, through the key it was opened through, issues one.
 */
final class SecondFactorFirstTest extends FrontendSecondFactorStepTestCase
{
    public function test_every_way_round_the_step_leaves_the_browser_with_no_code_and_the_right_answer_alone_gives_one(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);
        $other = $this->frontends->make();
        $code = $this->nextCode($made['secret']);

        $this->assertSignInNeeded($this->codeFor($handle), 'after the password alone');

        $this->begin($handle)->assertStatus(200);
        $this->assertSignInNeeded($this->codeFor($handle), 'after the step was begun');

        $this->answer($handle, 'authenticatorCode', $this->wrongCode($made['secret']))->assertStatus(400);
        $this->assertSignInNeeded($this->codeFor($handle), 'after a wrong answer');

        $this->answer($handle, 'authenticatorCode', $code, 'link')->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $this->assertSignInNeeded($this->codeFor($handle), 'after a right answer to a link\'s step');

        $elsewhere = $this->callOperation('POST', self::ANSWER, ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => $code], $other->headers($handle));
        $elsewhere->assertStatus(409)->assertJsonPath('error.code', 'signInRanOut');
        $this->assertSignInNeeded($this->codeFor($handle), 'after a right answer through another frontend\'s key');
        $this->assertNull($elsewhere->headers->get(FirstPartyCall::HANDLE_HEADER), 'The other key opens no browser for a refused answer.');

        $this->answer($handle, 'password', self::PASSWORD)->assertStatus(400);
        $this->assertSignInNeeded($this->codeFor($handle), 'after the password given again as the second factor');

        $this->assertSame([], $this->sessionsOf($made['person']));
        $this->assertSame(0, DB::table('oauth_auth_codes')->whereIn('client_id', [$this->frontend->client->id, $other->client->id])->count());

        $signedIn = $this->answer($handle, 'authenticatorCode', $code);

        $signedIn->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertInstanceOf(IssuedSignInCode::class, $this->codeFor($this->handleOf($signedIn)));
        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    public function test_a_right_answer_at_a_links_step_signs_nobody_in(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->linkOpened($made['person']);

        $answered = $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']), 'link');

        $answered->assertStatus(200)->assertJsonPath('state', 'newPasswordNeeded');
        $this->assertSignInNeeded($this->codeFor($this->handleOf($answered)), 'after the link\'s step');
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    /**
     * Assert that no code was issued, because the browser is not signed in.
     *
     * @param  IssuedSignInCode|Refusal  $issued  What the code's issue answered.
     * @param  string  $when  When, for the failure's words.
     */
    private function assertSignInNeeded(IssuedSignInCode|Refusal $issued, string $when): void
    {
        $this->assertInstanceOf(Refusal::class, $issued, "No code is issued {$when}.");
        $this->assertSame(RefusalCode::SignInNeeded, $issued->code, $when);
    }
}
