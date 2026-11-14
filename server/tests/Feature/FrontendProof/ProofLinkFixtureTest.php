<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use App\Contracts\People\SignInAddresses;
use Database\Fixtures\SignInPagesFixture;

/**
 * The sign-in pages' fixture's link for a fresh proof, which the browser specs of the dialog open as a
 * person's mailbox would hold it (docs/design.md SEC-59): it is for the proof the person's browser asked
 * last and that still waits, it lands at the frontend's path for a proof's link, its secret opens that
 * proof, and with no proof waiting none is made.
 */
final class ProofLinkFixtureTest extends FrontendProofTestCase
{
    public function test_the_link_is_for_the_proof_that_waits_and_lands_at_the_frontends_path(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id])->json('id');
        $address = (string) $this->app->make(SignInAddresses::class)->of($browser['person'])?->value;

        $path = $this->app->make(SignInPagesFixture::class)->proofLink($address);

        $this->assertStringStartsWith('/confirm/link?secret=', $path);
        $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => self::secretOf($path)])
            ->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
    }

    public function test_with_no_proof_waiting_no_link_is_made(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id])->json('id');
        $this->dialog($browser, "/frontendProofs/{$proofId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);
        $address = (string) $this->app->make(SignInAddresses::class)->of($browser['person'])?->value;

        $this->expectException(\InvalidArgumentException::class);
        $this->app->make(SignInPagesFixture::class)->proofLink($address);
    }
}
