<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\BegunFreshProof;
use App\Services\Admin\FreshProofs;
use App\Services\ConfirmLink\ProofLinks;
use App\Support\Admin\ConfirmOutcome;
use App\Support\Admin\PendingProof;
use App\Support\Admin\ProofType;
use App\Support\Api\ShownRefusal;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\FreshProofsHarness as Harness;
use Tests\Support\FakeApiTransport;
use Tests\Support\FixedClock;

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
        $this->assertSame([ProofType::FreshProof, Harness::PROOF_ID, [ProofType::SecondFactor]], [$kept?->type, $kept?->proofId, $kept?->madeBefore]);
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
        $this->assertSame(['secondFactor', '/admin/roles', '/confirm', ['authenticatorCode']], [$dialog['type'], $dialog['shownAt'], $dialog['sendTo'], $dialog['ways']], 'A link is never a way to give the second factor.');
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
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $proofs->signInAgain()->getTargetUrl(), 'The way to sign in is a path: no Host reaches it.');
        $this->assertSame('/api/v1/frontendSignIns/signOuts', $transport->calls[3]['path']);
        $this->assertSame([], $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.input'), 'The session entry holds none of the fields.');
        $this->assertSame(['a' => '1'], Harness::fields($this->session)->read((string) $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.fieldsAt')), 'Signing out does not forget the form kept across it.');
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
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $answer->getTargetUrl());
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/frontendProofs', '/api/v1/frontendSignIns/signOuts'], array_column($transport->calls, 'path'));
        $kept = PendingProof::fromStored((array) $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY));
        $this->assertSame([ProofType::FreshProof, null, [], '/page?tab=a'], [$kept?->type, $kept?->proofId, $kept?->input, $kept?->from]);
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

    public function test_a_second_press_that_waited_behind_the_first_on_the_old_session_is_told_it_was_sent(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $oldId = $this->session->getId();
        $oldSecret = $this->session->token();

        $this->assertInstanceOf(PendingProof::class, $proofs->answer($state, self::answer($state)));

        $this->assertNotSame($oldId, $this->session->getId());
        $queued = new Store('sample', $this->session->getHandler(), $oldId);
        $queued->start();
        $this->assertSame([FreshProofs::LEFT_BEHIND_KEY => true, 'state' => [$state]], [FreshProofs::LEFT_BEHIND_KEY => $queued->get(FreshProofs::LEFT_BEHIND_KEY), 'state' => array_keys((array) $queued->get(FreshProofs::SENT_KEY))]);
        $this->assertSame($oldSecret, $queued->token(), 'The press that waited carries the old forgery secret, which still passes.');
        $this->assertSame(['_flash', '_token', 'freshProofs'], self::sorted(array_keys($queued->all())));
        $this->assertSame(['leftBehind', 'sent'], self::sorted(array_keys((array) $queued->get('freshProofs'))), 'Nothing but the mark is left under the old id: no sign-in, no form.');
        $nobody = new FakeApiTransport;
        $this->assertSame(ConfirmOutcome::AlreadySent, Harness::proofs($queued, $nobody)->answer($state, self::answer($state)));
        $this->assertSame([], $nobody->calls);
    }

    public function test_a_kept_forms_fields_are_kept_apart_encrypted_and_gone_at_its_end_on_any_browsers_next_request(): void
    {
        $clock = new FixedClock(CarbonImmutable::now());
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun(expiresAt: $clock->now()->getTimestamp() + 300)]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true, clock: $clock);

        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'setPluginSetting', [], self::form(['value' => 'aPluginSecret4242']));

        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $this->assertStringNotContainsString('aPluginSecret4242', serialize($this->session->all()), 'The session entry holds none of the fields.');
        $files = glob(Harness::folder($this->session).'/*') ?: [];
        $this->assertCount(1, $files);
        $this->assertStringNotContainsString('aPluginSecret4242', (string) file_get_contents($files[0]), 'The fields are encrypted.');
        $this->assertSame(['value' => 'aPluginSecret4242'], $proofs->waitingUnder($state)?->input);

        $clock->advance(301);
        $another = new Store('another', $this->session->getHandler());
        $another->start();
        Harness::proofs($another, new FakeApiTransport, clock: $clock)->prune();

        $this->assertSame([], glob(Harness::folder($this->session).'/*') ?: [], 'Another browser\'s request removes them at their end.');
    }

    public function test_a_form_kept_from_a_refused_answer_waits_the_time_of_a_new_sign_in_and_not_what_was_left_of_the_dead_proof(): void
    {
        $clock = new FixedClock(CarbonImmutable::now());
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun(expiresAt: $clock->now()->getTimestamp() + 60)], [401, Harness::refused('signInNeeded')]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true, clock: $clock);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');

        $this->assertSame(ConfirmOutcome::SignInAgain, $proofs->answer($state, self::answer($state)));

        $kept = PendingProof::fromStored((array) $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY));
        $this->assertSame([null, $clock->now()->getTimestamp() + FreshProofs::SECOND_FACTOR_WAIT_SECONDS], [$kept?->proofId, $kept?->expiresAt]);
        $clock->advance(400);
        $back = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun(expiresAt: $clock->now()->getTimestamp() + 300)]]);
        $again = Harness::proofs($this->session, $back, signedIn: true, clock: $clock)->afterSignIn();
        $this->assertInstanceOf(RedirectResponse::class, $again, 'A sign-in that outlasts the refused proof still finds the form.');
        $this->assertSame(['a' => '1'], Harness::proofs($this->session, new FakeApiTransport([[200, Harness::token()]]), signedIn: true, clock: $clock)->waitingUnder((string) $this->session->get(FreshProofs::DIALOG_KEY.'.state'))?->input);
    }

    public function test_a_form_refused_for_the_second_factor_whose_operation_asks_no_proof_is_kept_across_a_new_sign_in_where_the_server_needs_one(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [401, Harness::refused('signInNeeded')], [204, '']]);

        $answer = Harness::proofs($this->session, $transport, signedIn: true)->roundTrip(new ShownRefusal('secondFactorNeeded', 'Give it again.'), 'readRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $answer->getTargetUrl());
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/frontendProofs/secondFactorAgainSteps', '/api/v1/frontendSignIns/signOuts'], array_column($transport->calls, 'path'));
        $this->assertSame(['secondFactor', '/form'], [$this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.type'), $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.path')]);
    }

    public function test_where_the_api_cannot_say_who_is_signed_in_nothing_is_begun_or_kept(): void
    {
        $transport = new FakeApiTransport([[503, Harness::refused('unavailable')]]);

        $answer = Harness::proofs($this->session, $transport, signedIn: true)->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());

        $this->assertInstanceOf(ShownRefusal::class, $answer);
        $this->assertSame('unexpected', $answer->code);
        $this->assertSame(['/api/v1/tokens/current'], array_column($transport->calls, 'path'), 'No proof is begun.');
        $this->assertNull($this->session->get(FreshProofs::SESSION_KEY));
        $this->assertNull($this->session->get(FreshProofs::DIALOG_KEY));
    }

    public function test_a_form_from_a_page_whose_query_holds_a_backslash_is_kept_with_the_pages_path_alone_and_still_waits(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true, cameFrom: 'https://frontend.mh.test/page?tab=a\\b');

        $answer = $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/page', $answer->getTargetUrl());
        $proofs->prune();
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $this->assertSame('/page', $proofs->waitingUnder($state)?->from, 'It is not dropped as run out at the next request.');
    }

    public function test_after_a_new_sign_in_the_form_waits_on_where_the_api_cannot_say_who_signed_in_or_will_not_begin_and_goes_once_it_is_asked(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [401, Harness::refused('signInNeeded')], [204, '']]);
        Harness::proofs($this->session, $transport, signedIn: true)->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $this->assertIsArray($this->session->get(FreshProofs::AFTER_SIGN_IN_KEY));

        $unreadable = Harness::proofs($this->session, new FakeApiTransport([[503, Harness::refused('unavailable')]]), signedIn: true)->afterSignIn();
        $this->assertSame(ConfirmOutcome::Unreachable, $unreadable);
        $this->assertIsArray($this->session->get(FreshProofs::AFTER_SIGN_IN_KEY), 'It still waits.');

        $held = Harness::proofs($this->session, new FakeApiTransport([[200, Harness::token()], [429, Harness::refused('overLimit')]]), signedIn: true)->afterSignIn();
        $this->assertInstanceOf(ShownRefusal::class, $held);
        $this->assertSame('overLimit', $held->code);
        $this->assertIsArray($this->session->get(FreshProofs::AFTER_SIGN_IN_KEY), 'It still waits.');

        $asked = Harness::proofs($this->session, new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]), signedIn: true)->afterSignIn();
        $this->assertInstanceOf(RedirectResponse::class, $asked);
        $this->assertNull($this->session->get(FreshProofs::AFTER_SIGN_IN_KEY), 'Asked anew, it waits under its new state alone.');
    }

    public function test_a_wrong_answer_after_which_the_server_answers_another_proof_keeps_the_form_waiting_for_that_one(): void
    {
        $other = 'Proof0000000000000000002';
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [400, Harness::refused('malformed')], [200, Harness::begun($other)], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');

        $this->assertInstanceOf(RedirectResponse::class, $proofs->answer($state, self::answer($state)));

        $this->assertSame($other, $proofs->waitingUnder($state)?->proofId);
        $this->assertInstanceOf(PendingProof::class, $proofs->answer($state, self::answer($state)));
        $this->assertSame('/api/v1/frontendProofs/'.$other.'/answers', $transport->calls[4]['path']);
    }

    public function test_where_the_proof_cannot_be_begun_again_for_want_of_a_sign_in_the_form_is_kept_across_one(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [400, Harness::refused('malformed')], [401, Harness::refused('signInNeeded')], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');

        $answer = $proofs->answer($state, self::answer($state));

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', $answer->getTargetUrl());
        $this->assertSame('/form', $this->session->get(FreshProofs::AFTER_SIGN_IN_KEY.'.path'));
    }

    public function test_a_press_by_link_gives_nothing_unless_the_link_that_landed_last_names_the_kept_forms_proof(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [200, Harness::begun()], [200, (string) json_encode(['freshProofId' => Harness::PROOF_ID])]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $links = new ProofLinks($this->session);
        $links->keepLanding(new LinkLanding(LandingOutcome::Opened, Harness::PERSON_ID, 'Proof0000000000000000009', 'Another action.'));

        $refused = $proofs->answer($state, self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'emailedLink']));

        $this->assertInstanceOf(RedirectResponse::class, $refused);
        $this->assertNotContains('/api/v1/frontendProofs/linkPresses', array_column($transport->calls, 'path'), 'No link was used for another action.');
        $this->assertSame('That link was for another action. Open the newest link we sent you, in this browser.', $this->session->get(FreshProofs::DIALOG_KEY.'.error'));

        $links->keepLanding(new LinkLanding(LandingOutcome::Opened, Harness::PERSON_ID, Harness::PROOF_ID, 'Do the sample action.'));

        $this->assertInstanceOf(PendingProof::class, $proofs->answer($state, self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'emailedLink'])));
        $this->assertSame('/api/v1/frontendProofs/linkPresses', $transport->calls[3]['path']);
    }

    public function test_the_confirm_press_cannot_change_the_kept_form_or_add_to_it(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form(['a' => '1', 'b' => '2']));
        $state = (string) $this->session->get(FreshProofs::DIALOG_KEY.'.state');
        $press = self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'recoveryCode', 'answer' => 'abcd-efgh', 'a' => 'changed', 'extra' => 'added']);

        $this->assertInstanceOf(PendingProof::class, $proofs->answer($state, $press));

        $this->assertSame(['a' => '1', 'b' => '2'], $press->request->all(), 'The screen sends exactly the fields first typed.');
    }

    public function test_a_role_holder_with_no_second_factor_refused_for_one_on_an_action_that_asks_a_proof_is_led_to_set_one_up_and_nothing_is_kept(): void
    {
        $setUpDue = (string) json_encode(['state' => 'setUpDue', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false]);
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun(ways: ['password'])], [200, $setUpDue]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);

        $answer = $proofs->roundTrip(new ShownRefusal('secondFactorNeeded', 'Give it again.'), 'createRole', [], self::form());

        $this->assertInstanceOf(RedirectResponse::class, $answer);
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/frontendProofs', '/api/v1/frontendProofs/secondFactorAgainSteps'], array_column($transport->calls, 'path'));
        $this->assertSame([], $this->session->get(FreshProofs::SESSION_KEY) ?? [], 'Nothing is kept: the password would bring no powers back.');
        $this->assertTrue($this->session->get(FreshProofs::SET_UP_KEY.'.setUpDue'));
        $this->assertTrue($proofs->dialogFor('/page')?->setUpDue);
    }

    public function test_a_dialog_is_drawn_again_while_its_form_waits_and_never_once_it_is_sent(): void
    {
        $transport = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()], [204, '']]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $proofs->roundTrip(new ShownRefusal('freshProofNeeded', 'Prove it.'), 'createRole', [], self::form());
        $this->session->ageFlashData();
        $this->session->ageFlashData();

        $dialog = $proofs->dialogFor('/page');

        $this->assertNotNull($dialog, 'A reload draws it again.');
        $this->assertEquals($dialog, $proofs->dialogFor('/page'), 'And again.');
        $this->assertNull($proofs->dialogFor('/other'));
        $proofs->answer($dialog->state, self::answer($dialog->state));
        $this->assertNull($proofs->dialogFor('/page'));
    }

    public function test_a_page_waiting_for_its_link_and_a_page_under_a_dialog_do_not_replace_each_other(): void
    {
        $again = (string) json_encode(['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $transport = new FakeApiTransport([[200, Harness::token()], [200, $again]]);
        $proofs = Harness::proofs($this->session, $transport, signedIn: true);
        $linkState = $proofs->pageWaitsForLink(new BegunFreshProof('ProofLink000000000000001', 'Change one\'s own password.', [], ['emailedLink'], false, null, false, new \DateTimeImmutable('+5 minutes')), 'changeOwnPassword', ['personId' => Harness::PERSON_ID], '/portal/security/password');

        $proofs->roundTrip(new ShownRefusal('secondFactorNeeded', 'Give it again.'), 'readPage', [], Request::create('https://frontend.mh.test/admin/roles'));

        $this->assertNotNull($proofs->waitingUnder($linkState), 'The page that waits for its link still waits.');
        $this->assertSame([$linkState, 'ProofLink000000000000001'], [$proofs->waitingForProof('ProofLink000000000000001')[0] ?? null, $proofs->waitingForProof('ProofLink000000000000001')[1]->proofId ?? null]);
        $this->assertCount(2, (array) $this->session->get(FreshProofs::SESSION_KEY));
    }

    public function test_a_form_with_a_field_of_a_sign_in_secrets_name_or_a_page_whose_address_holds_a_links_secret_is_kept_nowhere_but_the_settings_flag_is(): void
    {
        $refusal = new ShownRefusal('freshProofNeeded', 'Prove it.');
        $nothing = new FakeApiTransport;
        $proofs = Harness::proofs($this->session, $nothing, signedIn: true);

        $this->assertSame($refusal, $proofs->roundTrip($refusal, 'createRole', [], self::form(['code' => '123456'])));
        $lapsed = new ShownRefusal('secondFactorNeeded', 'Again.');
        $this->assertSame($lapsed, $proofs->roundTrip($lapsed, 'readPage', [], Request::create('https://frontend.mh.test/page?secret=aLinksSecret')));
        $this->assertSame([], $nothing->calls);
        $this->assertNull($this->session->get(FreshProofs::SESSION_KEY));

        $kept = new FakeApiTransport([[200, Harness::token()], [200, Harness::begun()]]);
        $this->assertInstanceOf(RedirectResponse::class, Harness::proofs($this->session, $kept, signedIn: true)->roundTrip($refusal, 'setSetting', [], self::form(['value' => 'v', 'secret' => '1'])));
        $this->assertCount(1, (array) $this->session->get(FreshProofs::SESSION_KEY), 'The settings form\'s flag is no secret.');
    }

    /**
     * The dialog's answer, by a recovery code, under a state.
     *
     * @param  string  $state  The state.
     */
    private static function answer(string $state): Request
    {
        return self::form([FreshProofs::STATE_FIELD => $state, 'way' => 'recoveryCode', 'answer' => 'abcd-efgh']);
    }

    /**
     * A list of names, sorted.
     *
     * @param  list<array-key>  $names  The names.
     * @return list<array-key>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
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
