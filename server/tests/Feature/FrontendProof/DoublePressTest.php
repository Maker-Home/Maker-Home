<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use App\Services\SecondFactor\SecondFactorService;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * A press of the dialog that arrives twice (docs/design.md R96, R128): the same right answer within
 * seconds is one answer, given once and answered as the first; a link pressed twice gives once; and a
 * press sent again with the handle a proof by password replaced finds no signed-in browser and gives
 * nothing, whatever it answers.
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

    public function test_a_link_pressed_twice_gives_once_and_is_answered_as_the_first(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');
        $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $browser['person']));
        $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => $secret])->assertStatus(200);

        $first = $this->dialog($browser, '/frontendProofs/linkPresses');
        $givenAt = $this->proof($proofId)->given_at;
        $again = $this->dialog($browser, '/frontendProofs/linkPresses');

        $first->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
        $again->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
        $this->assertEquals($givenAt, $this->proof($proofId)->given_at);
    }

    public function test_the_old_handle_a_proof_by_password_replaced_gives_nothing_with_another_answer(): void
    {
        $browser = $this->browser();
        $first = (string) $this->begin($browser)->json('id');
        $second = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id])->json('id');
        $old = $browser;

        $this->dialog($browser, "/frontendProofs/{$first}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);
        $replayed = $this->dialog($old, "/frontendProofs/{$second}/answers", ['way' => 'password', 'answer' => self::PASSWORD]);

        $replayed->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNotSame($browser['handle'], $old['handle'], 'The old handle is answered with a new, unknown session.');
        $this->assertNull($this->proof($second)->given_at);
    }
}
