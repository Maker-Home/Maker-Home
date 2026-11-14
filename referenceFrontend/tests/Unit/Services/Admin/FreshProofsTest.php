<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\Services\Admin\FreshProofs;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofKind;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\FreshProofsHarness as Harness;
use Tests\Support\FakeApiTransport;

final class FreshProofsTest extends TestCase
{
    private Store $session;

    #[\Override]
    protected function setUp(): void
    {
        $this->session = new Store('sample', new ArraySessionHandler(10));
        $this->session->start();
    }

    public function test_a_form_refused_for_the_second_factor_whose_operation_also_asks_a_proof_begins_the_proof_at_once(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]);

        $answer = Harness::proofs($this->session, $transport, signedIn: true)->roundTrip(new ShownRefusal('secondFactorNeeded', 'Give it again.'), 'createRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/frontendProofs'], array_column($transport->calls, 'path'));
        $kept = PendingProof::fromStored(array_values((array) $this->session->get(FreshProofs::SESSION_KEY))[0]);
        $this->assertSame([ProofKind::FreshProof, Harness::PROOF_ID, [ProofKind::SecondFactor]], [$kept?->kind, $kept?->proofId, $kept?->madeBefore]);
    }

    public function test_a_page_refused_for_the_second_factor_begins_giving_it_again_and_is_drawn_refused_under_the_dialog(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, (string) json_encode(['state' => 'ask', 'ways' => ['authenticatorCode', 'emailedLink'], 'passkeyOptions' => null, 'elsewhere' => false])]]);
        $refusal = new ShownRefusal('secondFactorNeeded', 'Give it again.');

        $answer = Harness::proofs($this->session, $transport, signedIn: true)->roundTrip($refusal, 'readPage', [], Request::create('https://frontend.mh.test/admin/roles?cursor=next'));

        $this->assertSame($refusal, $answer);
        $this->assertSame('/api/v1/frontendProofs/secondFactorAgainSteps', $transport->calls[1]['path']);
        $dialog = $this->session->get(FreshProofs::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $this->assertSame(['secondFactor', '/admin/roles', '/confirm', ['authenticatorCode']], [$dialog['kind'], $dialog['shownAt'], $dialog['sendTo'], $dialog['ways']], 'A link is never a way to give the second factor.');
    }

    public function test_an_answer_given_puts_the_kept_fields_back_once_and_a_second_press_is_told_it_was_sent(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $this->assertIsString($state);
        $answer = self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'recoveryCode', 'answer' => 'abcd-efgh']);

        $given = $proofs->answer($state, $answer);

        $this->assertInstanceOf(PendingProof::class, $given);
        $this->assertSame(['a' => '1'], $answer->request->all(), 'Only the kept fields reach the screen.');
        $this->assertTrue($answer->attributes->get(FreshProofs::RESUMED));
        $this->assertSame('/page?tab=a', FreshProofs::resumedFrom($answer));
        $this->assertSame(['way' => 'recoveryCode', 'answer' => 'abcd-efgh'], $transport->sent[2]['body']);
        $this->assertSame('/api/v1/frontendProofs/'.Harness::PROOF_ID.'/answers', $transport->calls[2]['path']);
        $this->assertSame(ConfirmOutcome::AlreadySent, $proofs->answer($state, self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'recoveryCode', 'answer' => 'abcd-efgh'])));
        $this->assertCount(3, $transport->calls);
    }

    public function test_an_answer_the_server_says_needs_a_new_sign_in_keeps_the_form_across_it_for_the_same_person(): void
    {
        $refused = (string) json_encode(['error' => ['code' => 'signInNeeded', 'message' => 'Sign in again.', 'devMessage' => 'No.', 'fields' => []]]);
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [401, $refused], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');

        $outcome = $proofs->answer($state, self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'authenticatorCode', 'answer' => '123456']));

        $this->assertSame(ConfirmOutcome::SignInAgain, $outcome);
        $this->assertSame([], $this->session->get(FreshProofs::SESSION_KEY));
        $this->assertSame('https://frontend.mh.test/signIn?returnTo=%2Fconfirm%2Fagain', $proofs->signInAgain()->getTargetUrl());
        $this->assertSame('/api/v1/frontendSignIns/signOuts', $transport->calls[3]['path']);
        $this->assertSame(['a' => '1'], $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.input'), 'Signing out does not forget the form kept across it.');
        $this->assertNull($this->session->get(FreshProofs::SENT_KEY), 'Signing out forgets the rest of the browser\'s session.');
        $this->assertFalse($proofs->wasSent($state));
    }

    public function test_a_proof_the_server_will_not_begin_for_want_of_a_sign_in_keeps_the_form_across_a_new_one_and_asks_it_once_the_person_is_back(): void
    {
        $refused = (string) json_encode(['error' => ['code' => 'signInNeeded', 'message' => 'Sign in again.', 'devMessage' => 'No.', 'fields' => []]]);
        $transport = new FakeApiTransport([[200, Harness::token()], [401, $refused], [204, ''], [200, Harness::begun()]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);

        $answer = $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('https://frontend.mh.test/signIn?returnTo=%2Fconfirm%2Fagain', $answer->getTargetUrl());
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/frontendProofs', '/api/v1/frontendSignIns/signOuts'], array_column($transport->calls, 'path'));
        $kept = PendingProof::fromStored((array) $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY));
        $this->assertSame([ProofKind::FreshProof, null, ['a' => '1'], '/page?tab=a'], [$kept?->kind, $kept?->proofId, $kept?->input, $kept?->from]);
        $this->assertNull($this->session->get(FreshProofs::DIALOG_KEY), 'No dialog is drawn for a proof that was not begun.');

        $again = $proofs->afterSignIn();

        $this->assertInstanceOf(RedirectResponse::class, $again);
        $this->assertSame('/page?tab=a', $again->getTargetUrl());
        $this->assertSame('/api/v1/frontendProofs', $transport->calls[3]['path']);
        $this->assertSame('/form', $this->session->get(FreshProofs::DIALOG_KEY.'.sendTo'));
    }

    public function test_a_form_sent_from_a_page_that_cannot_be_opened_again_draws_the_dialog_over_the_page_at_its_own_address(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true, cameFrom: 'https://frontend.mh.test/form/review');

        $answer = $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/form', $answer->getTargetUrl());
        $this->assertSame('/form', $this->session->get(FreshProofs::DIALOG_KEY.'.shownAt'));
    }

    public function test_a_form_from_nowhere_the_frontend_opens_at_an_address_it_does_not_open_draws_the_dialog_over_the_home_page(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true, cameFrom: 'https://frontend.mh.test/nowhere?tab=a');

        $answer = $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], Request::create('https://frontend.mh.test/form/review', 'POST', ['a' => '1']));

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/', $answer->getTargetUrl());
    }

    public function test_an_answer_with_nobody_signed_in_finds_nothing_and_one_the_api_cannot_place_leaves_the_form_waiting(): void
    {
        $nobody = new FakeApiTransport;
        $this->assertSame(ConfirmOutcome::NothingWaits, Harness::proofs($this->session, $nobody)->answer('aState', self::form([FreshProofs::STATE_FIELD => 'aState'])));
        $this->assertSame([], $nobody->calls);

        $unreachable = new FakeApiTransport([[503, (string) json_encode(['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Later.', 'fields' => []]])]]);
        $this->assertSame(ConfirmOutcome::Unreachable, Harness::proofs($this->session, $unreachable, signedIn: true)->answer('aState', self::form([FreshProofs::STATE_FIELD => 'aState'])));
        $this->assertCount(1, $unreachable->calls, 'Nothing but who is signed in was asked.');
    }

    public function test_a_form_that_holds_a_sign_in_secret_is_kept_nowhere_and_shown_refused(): void
    {
        $transport = new FakeApiTransport;
        $refusal = new ShownRefusal('freshProofNeeded', 'Prove it.');

        $answer = Harness::proofs($this->session, $transport, signedIn: true)->roundTrip($refusal, 'changeOwnPassword', ['personId' => 'P'], self::form(['password' => 'aNewOne']));

        $this->assertSame($refusal, $answer);
        $this->assertSame([], $transport->calls);
        $this->assertNull($this->session->get(FreshProofs::SESSION_KEY));
    }

    public function test_a_refusal_that_asks_for_neither_is_shown_as_it_came(): void
    {
        $transport = new FakeApiTransport;
        $refusal = new ShownRefusal('notFound', 'No such record.');

        $this->assertSame($refusal, Harness::proofs($this->session, $transport)->roundTrip($refusal, 'createRole', [], self::form()));
        $this->assertSame([], $transport->calls);
    }

    /**
     * A form sent to `/form`.
     *
     * @param  array<string, string>  $fields  What it sends; one field of its own when none are given.
     */
    private static function form(array $fields = ['a' => '1']): Request
    {
        return Request::create('https://frontend.mh.test/form', 'POST', $fields);
    }
}
