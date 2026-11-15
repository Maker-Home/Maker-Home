<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * A press of the dialog that arrives twice (docs/design.md R96, R128): the same right answer within
 * seconds is one answer, given once and answered as the first. A real second press carries the handle the
 * first was sent with, so each second press here is sent with the handle from before the first: a proof
 * through a first-party frontend gives the browser no new handle, and the browser stays signed in to its
 * own session afterwards.
 */
final class DoublePressTest extends FrontendProofTestCase
{
    public function test_the_same_right_recovery_code_pressed_twice_is_one_answer(): void
    {
        $browser = $this->browser(secondFactor: true);
        $codes = $this->recoveryCodes($browser['person']);
        $proofId = (string) $this->begin($browser)->json('id');
        $path = "/frontendProofs/{$proofId}/answers";

        $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0]])->assertStatus(204);
        $givenAt = $this->proof($proofId)->given_at;
        $this->travel(1)->seconds();
        $this->dialog($browser, $path, ['way' => 'recoveryCode', 'answer' => $codes[0]])->assertStatus(204);

        $this->assertEquals($givenAt, $this->proof($proofId)->given_at, 'Given once.');
        $this->assertSame(count($codes) - 1, $this->app->make(SecondFactorService::class)->unusedRecoveryCodes($browser['person']), 'One code used.');
    }

    public function test_a_link_pressed_twice_with_the_first_handle_gives_once_and_the_browser_stays_signed_in(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');
        $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $browser['person']));
        $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => $secret])->assertStatus(200);
        $before = $browser;

        $first = $this->dialog($browser, '/frontendProofs/linkPresses');
        $givenAt = $this->proof($proofId)->given_at;
        $again = $this->dialog($before, '/frontendProofs/linkPresses');

        $first->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
        $again->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
        $this->assertEquals($givenAt, $this->proof($proofId)->given_at, 'Given once.');
        $this->assertSame($before['handle'], $browser['handle'], 'A proof gives the browser no new handle.');
        $this->stillSignedIn($before);
    }

    public function test_a_proof_by_password_pressed_twice_with_the_first_handle_is_answered_as_the_first(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');
        $before = $browser;

        $first = $this->dialog($browser, "/frontendProofs/{$proofId}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);
        $givenAt = $this->proof($proofId)->given_at;
        $this->travel(1)->seconds();
        $again = $this->dialog($before, "/frontendProofs/{$proofId}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);

        $first->assertStatus(204);
        $again->assertStatus(204);
        $this->assertNotNull($givenAt);
        $this->assertEquals($givenAt, $this->proof($proofId)->given_at, 'Given once.');
        $this->assertSame($before['handle'], $browser['handle'], 'A proof gives the browser no new handle.');
        $this->stillSignedIn($before);
    }

    /**
     * Assert that a browser's handle is still signed in to its own sign-in session: a proof begun with it
     * is answered with an id, not `signInNeeded`.
     *
     * @param  array{person: Person, session: SignInSession, token: array<string, string>, handle: string}  $browser  The browser.
     */
    private function stillSignedIn(array $browser): void
    {
        $answer = $this->dialog($browser, '/frontendProofs', ['operationId' => 'makePersonalToken', 'pathParameters' => (object) ['personId' => $browser['person']->public_id]]);
        $answer->assertStatus(200);
        $this->assertIsString($answer->json('id'));
    }
}
