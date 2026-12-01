<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Disputes\ShowDispute;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * A dispute's and a case of a failed payment's pages under the record head (docs/design.md ADM-1, PAY-11,
 * PAY-26, PAY-35): each opened from its list steps through it, its neighbors read with the list's own
 * filters; opened from another page of the admin screens it goes back there, and opened directly Back alone
 * leads to the list of disputes or to the payer's account. Neither draws Save: a dispute's Record a chargeback
 * and a case's Log a contact stand where Save would, a case's other acts in More, each with the key and the
 * tag it sent before, and a note is added from Add note on the Notes card. Each press comes back to the page
 * as it was opened, and a press the person is known not to be allowed sends nothing and is drawn for them.
 */
final class DisputeAndRecoveryPagesTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with disputes and cases. */
    private const array TREASURER = ['money.dispute.view', 'money.dispute.edit', 'money.payment.view', 'money.payment.edit', 'money.refund.create', 'money.charge.view', 'money.recoveryCase.view', 'money.recoveryCase.edit', 'money.recoveryCase.hold', 'money.recoveryCase.release', 'money.recoveryCase.close', 'money.graceExtension.edit', 'money.graceExtension.delete', 'members.person.view', 'money.account.view', 'members.membership.view'];

    /** A person who reads disputes and cases and may change neither. */
    private const array READER = ['money.dispute.view', 'money.recoveryCase.view', 'members.person.view', 'money.account.view', 'members.membership.view'];

    /** The board's Open view, as its address carries it. */
    private const string BOARD = '/admin/recoveryCases?standing=retrying%2CwaitingOnMember%2CwithAdmins&type=membershipTerm&contacted=no&view=built-in-open';

    public function test_a_dispute_opened_from_its_list_steps_through_it_with_the_filter_the_list_holds(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute').'/neighbors', 200, self::neighbors('Sample Payer, $18.00', 'Sample Payer'));
        $list = '/admin/disputes?open=yes';
        $kept = ListAddress::FIELD.'='.rawurlencode($list);

        $html = (string) $this->get('/admin/disputes/'.A::id('dispute').'?'.$kept)->assertOk()->getContent();
        $direct = (string) $this->get('/admin/disputes/'.A::id('dispute'))->assertOk()->getContent();

        $this->assertSame([['open' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/disputes/'.A::id('dispute').'/neighbors'), 'query'), 'The neighbors are read once, with the filter, and not for a page opened directly.');
        $head = InPlace::part($html, 'disputeHead');
        $this->assertStringContainsString('href="'.e($list).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/disputes/'.A::id('before')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/disputes/'.A::id('after')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('Previous result: Sample Payer, $18.00', $head);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $head);
        $alone = InPlace::part($direct, 'disputeHead');
        $this->assertStringContainsString('href="http://localhost/admin/disputes" title="Back to Disputes" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_a_dispute_stands_under_the_head_with_record_a_chargeback_where_save_would_and_add_note_on_its_card(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('won'), 200, M::dispute('won', ['state' => 'won']));

        $html = (string) $this->get('/admin/disputes/'.A::id('dispute'))->assertOk()->getContent();
        $won = (string) $this->get('/admin/disputes/'.A::id('won'))->assertOk()->getContent();

        $head = InPlace::part($html, 'disputeHead');
        $this->assertStringContainsString('<h1 class="page-title">Dispute by Sample Payer</h1>', $head);
        $this->assertStringContainsString('data-testid="disputeState"', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A dispute has no field, so no Save.');
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/payments/'.A::id('payment').'/outsideRefund" data-mh-modal(="")? data-mh-target="disputeHead"[^>]*data-testid="recordChargeback"#', $head);
        $this->assertStringContainsString('href="#disputeSection"', $head);
        $this->assertStringContainsString('href="#disputeNotesSection"', $head);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/disputes/'.A::id('dispute').'/note" data-mh-modal(="")? data-mh-target="disputeNotes disputeHead"[^>]*data-testid="addNote"#', InPlace::part($html, 'disputeNotes'));
        $this->assertStringNotContainsString('<form method="post" action="http://localhost/admin/disputes/'.A::id('dispute').'/notes"', $html, 'No form stands open on a card.');
        $this->assertStringNotContainsString('data-testid="recordChargeback"', $won, 'A dispute won offers nothing to record.');
    }

    public function test_a_note_is_added_from_its_form_and_comes_back_to_the_dispute_as_it_was_opened(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = '/admin/disputes/'.A::id('dispute');
        $kept = '?'.ListAddress::FIELD.'='.rawurlencode('/admin/disputes?open=yes');
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $this->api->answer('POST', '/api/v1/disputes/'.A::id('dispute').'/notes', 201, M::dispute('dispute'));

        $form = (string) $this->get($page.'/note'.$kept)->assertOk()->getContent();
        $this->from('http://localhost'.$page.$kept)->post($page.'/notes', ['words' => 'Sent the agreement.', 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect('http://localhost'.$page.$kept);

        $this->assertStringContainsString('data-testid="noteForm"', $form);
        $this->assertStringContainsString('href="http://localhost'.$page.e($kept).'"', $form, 'Its way back keeps the place the page was opened from.');
        $sent = $this->api->callsTo('POST', '/api/v1/disputes/'.A::id('dispute').'/notes');
        $this->assertCount(1, $sent);
        $this->assertSame(str_repeat('a', 32), $sent[0]['headers']['Idempotency-Key']);
        $this->assertSame('The note is added.', session('admin.done'));
    }

    public function test_a_dispute_opened_from_another_page_carries_that_pages_address_and_goes_back_there(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $page = '/admin/disputes/'.A::id('dispute');
        $payment = '/admin/payments/'.A::id('payment');

        $this->withHeader('referer', 'http://localhost'.$payment)->get($page)
            ->assertStatus(303)->assertRedirect('http://localhost'.$page.'?'.ListAddress::FIELD.'='.rawurlencode($payment));
        $this->withHeader('referer', 'http://localhost'.$page.'/note')->get($page)->assertOk();
        $html = (string) $this->get($page.'?'.ListAddress::FIELD.'='.rawurlencode($payment))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e($payment).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', InPlace::part($html, 'disputeHead'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/disputes/'.A::id('dispute').'/neighbors'), 'An address that is no list of disputes asks no neighbors.');
    }

    public function test_a_case_opened_from_the_board_steps_through_it_with_the_filters_the_board_holds(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case').'/neighbors', 200, self::neighbors('Sample Payer, Sample Plan dues', 'Sample Payer, Cubby'));
        $kept = ListAddress::FIELD.'='.rawurlencode(self::BOARD);

        $html = (string) $this->get('/admin/recoveryCases/'.A::id('case').'?'.$kept)->assertOk()->getContent();
        $direct = (string) $this->get('/admin/recoveryCases/'.A::id('case'))->assertOk()->getContent();

        $this->assertSame([['standing' => 'retrying,waitingOnMember,withAdmins', 'type' => 'membershipTerm', 'contacted' => 'false']], array_column($this->api->callsTo('GET', '/api/v1/recoveryCases/'.A::id('case').'/neighbors'), 'query'), 'The neighbors are read once, with the board\'s filters.');
        $head = InPlace::part($html, 'caseHead');
        $this->assertStringContainsString('href="'.e(self::BOARD).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/recoveryCases/'.A::id('after')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('Next result: Sample Payer, Cubby', $head);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/recoveryCases/'.A::id('case').'?'.e($kept).'&amp;messagesCursor=olderMessages"', $html, 'A pager keeps the place the page was opened from.');
        $alone = InPlace::part($direct, 'caseHead');
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('payer').'/account" title="Back to Sample Payer\'s account" data-testid="back"', $alone);
    }

    public function test_every_filter_of_the_board_is_carried_to_the_cases_neighbors_as_to_the_board(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case').'/neighbors', 200, self::neighbors('Sample Payer, Sample Plan dues', 'Sample Payer, Cubby'));
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([]));
        $boards = [
            '/admin/recoveryCases?standing=withAdmins&type=itemTerm&from=2030-01-01&until=2030-02-07&contacted=yes&held=yes',
            '/admin/recoveryCases?standing=ended&datePreset=last30Days&held=no',
        ];

        foreach ($boards as $board) {
            $this->get($board)->assertOk();
            $this->get('/admin/recoveryCases/'.A::id('case').'?'.ListAddress::FIELD.'='.rawurlencode($board))->assertOk();
        }

        $listed = array_map(static function (array $call): array {
            unset($call['returnTotalSize']);

            return $call;
        }, array_column($this->api->callsTo('GET', '/api/v1/recoveryCases'), 'query'));
        $placed = array_column($this->api->callsTo('GET', '/api/v1/recoveryCases/'.A::id('case').'/neighbors'), 'query');
        $this->assertSame([
            ['standing' => 'withAdmins', 'type' => 'itemTerm', 'from' => '2030-01-01', 'until' => '2030-02-07', 'contacted' => 'true', 'held' => 'true'],
            ['standing' => 'ended', 'datePreset' => 'last30Days', 'held' => 'false'],
        ], $placed, 'Every filter of the board reaches the read of the case\'s neighbors.');
        $this->assertSame($listed, $placed, 'And the same as the board was read with.');
    }

    public function test_a_case_stands_under_the_head_with_log_a_contact_where_save_would_and_its_acts_in_more(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());

        $html = (string) $this->get('/admin/recoveryCases/'.A::id('case'))->assertOk()->getContent();

        $head = InPlace::part($html, 'caseHead');
        $this->assertStringContainsString('<h1 class="page-title">Recovery case: Sample Payer</h1>', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A case has no field, so no Save.');
        $this->assertMatchesRegularExpression('#<a class="btn[^"]*" href="http://localhost/admin/recoveryCases/'.A::id('case').'/contact" data-mh-modal(="")? data-mh-target="caseHead caseActs caseSummary messagesList notesList"[^>]*data-testid="logContact"#', $head);
        $more = (int) strpos($head, 'dropdown-menu');
        foreach (['sendReminder', 'holdCase', 'extendGrace', 'closeCase'] as $act) {
            $this->assertGreaterThan($more, (int) strpos($head, 'data-testid="'.$act.'"'), $act.' stands in More.');
        }
        $this->assertGreaterThan(0, $more);
        $this->assertMatchesRegularExpression('#<a class="dropdown-item text-danger"[^>]*data-testid="closeCase"#', $head, 'Close keeps the danger colour of an act that asks first.');
        foreach (['caseSection', 'caseMessagesSection', 'caseNotesSection'] as $section) {
            $this->assertStringContainsString('href="#'.$section.'"', $head);
        }
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/recoveryCases/'.A::id('case').'/note" data-mh-modal(="")? data-mh-target="notesList caseHead caseActs caseSummary messagesList"[^>]*data-testid="addNote"#', InPlace::part($html, 'notesList'));
        $this->assertStringNotContainsString('name="contact"', $html, 'No form stands open on a card.');
    }

    public function test_send_a_reminder_stands_in_more_with_its_key_and_opens_again_refused(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = '/admin/recoveryCases/'.A::id('case');
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder', 409, A::refusal('caseNotOpen', 'You can\'t send a reminder for a case that is ended.'));

        $this->from('http://localhost'.$page)->post($page.'/reminders', ['idempotencyKey' => str_repeat('r', 32)])->assertRedirect('http://localhost'.$page);
        $html = (string) $this->get($page)->getContent();

        $this->assertSame(str_repeat('r', 32), $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder')[0]['headers']['Idempotency-Key']);
        $box = InPlace::part($html, 'caseHead');
        $this->assertStringContainsString('data-testid="sendReminder" open="" data-mh-confirm-action-opens=""', $box, 'Its box opens again.');
        $this->assertStringContainsString('You can\'t send a reminder for a case that is ended.', $box, 'Its refusal stands inside its box.');
    }

    public function test_each_press_of_a_case_comes_back_to_the_page_as_it_was_opened(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = '/admin/recoveryCases/'.A::id('case');
        $kept = '?'.ListAddress::FIELD.'='.rawurlencode(self::BOARD);
        $opened = 'http://localhost'.$page.$kept;
        $held = self::openCase(['hold' => ['reason' => 'Payday.', 'heldAt' => A::MOMENT, 'heldBy' => null, 'expectedPaymentOn' => null], 'graceEndsOn' => '2030-02-01', 'graceExtension' => ['until' => '2030-02-01', 'reason' => 'Asked.', 'extendedAt' => A::MOMENT, 'extendedBy' => null]]);
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, $held);
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder', 202, self::openCase());
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/release', 200, self::openCase());
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/hold', 200, $held);
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/close', 200, self::openCase(['standing' => 'ended', 'closedAt' => A::MOMENT]));
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/notes', 201, ['id' => A::id('note'), 'etag' => '"r0000000000000000000000000000a5a5"', 'words' => 'Called.', 'contact' => false, 'writtenAt' => A::MOMENT, 'writtenBy' => null]);
        $this->api->fallback('PUT', '/api/v1/memberships/'.A::id('membership').'/graceExtension', 200, B::membership());
        $this->api->fallback('DELETE', '/api/v1/memberships/'.A::id('membership').'/graceExtension', 200, B::membership());

        $presses = [
            ['POST', $page.'/reminders', ['idempotencyKey' => str_repeat('r', 32)]],
            ['DELETE', $page.'/hold', ['etag' => '"rTestTag"']],
            ['DELETE', $page.'/graceExtension', ['etag' => '"rTestTag"']],
            ['PUT', $page.'/hold', ['reason' => 'Lost their job.', 'etag' => '"rTestTag"']],
            ['PUT', $page.'/graceExtension', ['until' => '2030-03-01', 'reason' => 'Asked again.', 'etag' => '"rTestTag"']],
            ['POST', $page.'/closure', ['reason' => 'Paid in person.', 'etag' => '"rTestTag"']],
            ['POST', $page.'/notes', ['form' => ShowRecoveryCase::NOTE_FORM, 'words' => 'Called.', 'idempotencyKey' => str_repeat('n', 32)]],
        ];
        foreach ($presses as [$method, $path, $body]) {
            // Each press is sent to its address as the page draws it, carrying where the page was opened from.
            $answer = $this->{strtolower($method)}($path.$kept, $body);
            $this->assertSame($opened, $answer->headers->get('Location'), "{$method} {$path} comes back to the page as it was opened.");
        }

        foreach (['sendReminder', 'release', 'hold', 'close', 'notes'] as $act) {
            $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/'.$act), "{$act} is sent once.");
        }
        $this->assertSame(str_repeat('r', 32), $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder')[0]['headers']['Idempotency-Key']);
        $this->assertSame(str_repeat('n', 32), $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/notes')[0]['headers']['Idempotency-Key']);
        $this->assertSame(['reason' => 'Lost their job.'], $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/hold')[0]['body']);
        $this->assertSame(['reason' => 'Paid in person.'], $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/close')[0]['body']);
        $this->assertSame(['until' => '2030-03-01', 'reason' => 'Asked again.'], $this->api->callsTo('PUT', '/api/v1/memberships/'.A::id('membership').'/graceExtension')[0]['body']);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/memberships/'.A::id('membership').'/graceExtension'));
    }

    public function test_a_press_the_person_may_not_make_is_refused_before_anything_is_sent_and_drawn_for_them(): void
    {
        $this->signInHolding(self::READER);
        $page = '/admin/recoveryCases/'.A::id('case');
        $dispute = '/admin/disputes/'.A::id('dispute');
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));

        $this->from('http://localhost'.$page)->post($page.'/reminders', ['idempotencyKey' => str_repeat('r', 32)])->assertRedirect('http://localhost'.$page);
        $this->assertSame(['form' => ShowRecoveryCase::REMINDER_FORM, 'code' => 'permissionMissing', 'message' => NoPermission::WORDS, 'fields' => []], session(AdminFeedback::REFUSAL));
        $notice = InPlace::part((string) $this->get($page)->getContent(), 'caseActs');
        $this->from('http://localhost'.$page)->delete($page.'/hold', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$page);
        $this->from('http://localhost'.$page)->delete($page.'/graceExtension', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$page);
        $this->put($page.'/hold', ['reason' => 'Lost their job.', 'etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$page.'/hold');
        $holdForm = (string) $this->get($page.'/hold')->getContent();
        $this->put($page.'/graceExtension', ['until' => '2030-03-01', 'reason' => 'Asked.', 'etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$page.'/graceExtension');
        $this->post($page.'/closure', ['reason' => 'Paid.', 'etag' => '"rTestTag"'])->assertRedirect('http://localhost'.$page.'/close');
        $this->post($page.'/notes', ['form' => ShowRecoveryCase::NOTE_FORM, 'words' => 'Called.', 'idempotencyKey' => str_repeat('n', 32)])->assertRedirect('http://localhost'.$page.'/note');
        $noteForm = (string) $this->get($page.'/note')->getContent();
        $this->post($dispute.'/notes', ['words' => 'Sent.', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('http://localhost'.$dispute.'/note');
        $disputeForm = (string) $this->get($dispute.'/note')->getContent();

        $this->assertStringContainsString(NoPermission::WORDS, $notice, 'The reminder\'s box is not drawn for them, so its refusal stands as a notice under the head.');
        foreach (['hold form' => $holdForm, 'note form' => $noteForm, 'dispute\'s note form' => $disputeForm] as $which => $drawn) {
            $this->assertStringContainsString(NoPermission::WORDS, $drawn, "The {$which}'s refusal stands in its form.");
        }
        foreach (['sendReminder', 'release', 'hold', 'close', 'notes'] as $act) {
            $this->assertSame([], $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/'.$act), "Nothing is sent to {$act}.");
        }
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/memberships/'.A::id('membership').'/graceExtension'));
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/memberships/'.A::id('membership').'/graceExtension'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/disputes/'.A::id('dispute').'/notes'));
    }

    public function test_where_the_token_cannot_be_read_the_press_is_sent_for_the_server_to_answer(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 503, A::refusal('unavailable', 'Try again in a moment.'));
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder', 202, self::openCase());
        $this->api->answer('POST', '/api/v1/disputes/'.A::id('dispute').'/notes', 201, M::dispute('dispute'));

        $this->post('/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('a', 32)]);
        $this->post('/admin/disputes/'.A::id('dispute').'/notes', ['words' => 'Sent.', 'idempotencyKey' => str_repeat('b', 32)]);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder'), 'Nothing is known of the person\'s permissions, so the server decides.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/disputes/'.A::id('dispute').'/notes'));
    }

    public function test_a_note_form_opened_by_a_person_who_may_not_add_one_draws_its_save_disabled(): void
    {
        $this->signInHolding(self::READER);
        $this->api->fallback('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());

        foreach (['/admin/disputes/'.A::id('dispute').'/note', '/admin/recoveryCases/'.A::id('case').'/note'] as $form) {
            self::assertControlDisabled($this->get($form)->assertOk(), 'modalSave');
        }
    }

    public function test_the_disputes_and_the_cases_acts_are_drawn_disabled_without_the_permission(): void
    {
        $this->signInHolding(self::READER);
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, M::dispute('dispute'));
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::openCase());

        $dispute = $this->get('/admin/disputes/'.A::id('dispute'));
        $case = $this->get('/admin/recoveryCases/'.A::id('case'));

        foreach (['recordChargeback', 'addNote'] as $control) {
            self::assertControlDisabled($dispute, $control);
        }
        foreach (['logContact', 'sendReminder', 'holdCase', 'closeCase', 'addNote'] as $control) {
            self::assertControlDisabled($case, $control);
        }
        $this->assertSame(ShowDispute::HEAD, 'disputeHead');
    }

    /**
     * An open case of a membership's dues, waiting on the admins, with its messages and notes.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function openCase(array $fields = []): array
    {
        return B::recoveryCase('case', [
            'standing' => 'withAdmins',
            'nextStep' => ['type' => 'contact', 'on' => '2030-01-22'],
            'linkOpenedAt' => null, 'lastMessageAt' => null, 'lastContactAt' => null, 'hold' => null,
            'graceEndsOn' => '2030-02-01', 'graceExtension' => null,
            'included' => ['messages' => A::list([], 'olderMessages'), 'notes' => A::list([])],
            ...$fields,
        ]);
    }

    /**
     * A list's answer of a record's neighbors: the record second of three.
     *
     * @param  string  $before  The name of the record before.
     * @param  string  $after  The name of the record after.
     * @return array<string, mixed>
     */
    private static function neighbors(string $before, string $after): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $before],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $after],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }
}
