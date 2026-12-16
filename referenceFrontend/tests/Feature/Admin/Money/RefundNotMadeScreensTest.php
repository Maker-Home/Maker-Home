<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Payments\RefundOfItem;
use App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder;
use App\Http\Controllers\Admin\TaskLists\ShowTaskList;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * A refund for a canceled session that was not made, on the treasurer's task list of payments with no member
 * (docs/design.md EVT-8, PAY-10, QUE-2, QUE-3): the item says why, with the amount owed, and offers the
 * payment's own Refund, not for a payment made outside this site, and Record a refund made outside. Each
 * opens the payment's form in a modal holding the amount owed and the item's lines, sends the amount as
 * those lines, and a refund recorded outside redraws the task list's tasks in place with a notice; a refusal is
 * drawn in the modal. Both are drawn disabled for a person who may not refund. Each form reads the item
 * again and keeps only its lines, at no more than it owes, whatever the address was edited to name. An
 * order made from the item goes on to its page marked as from the task list, which goes back to the task list,
 * and its confirmation does too; one from the payment's page goes back to the payment.
 */
final class RefundNotMadeScreensTest extends AdminScreenTestCase
{
    /** What a treasurer holds. */
    private const array TREASURER = ['money.charge.view', 'money.refundOrder.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle', 'money.dispute.view', 'members.person.view', 'members.personPhoto.view'];

    /** The task list's page. */
    private const string TASK_LIST = 'http://localhost/admin/task-lists/paymentsWithNoMember';

    /** The two forms opened from the item, by their page's last step. */
    private const array FORMS = ['refund', 'external-refund'];

    /** The order's page, opened from the task list. */
    private const string ORDER_FROM_TASK_LIST = 'http://localhost/admin/refund-orders/orderxxx?from=taskList';

    /** The task list's tasks, as the API lists them. */
    private const string ITEMS = '/api/v1/taskLists/paymentsWithNoMember/tasks';

    public function test_each_cause_says_why_with_the_amount_and_refund_is_not_offered_for_money_paid_outside(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed'), self::item('outside', 'paidExternally'), self::item('refused', 'refundRefused')]));

        $html = (string) $this->get('/admin/task-lists/paymentsWithNoMember')->assertOk()->getContent();

        $this->assertStringContainsString('The refund of $25.00 for a canceled session failed at the payment company. Refund it again, or record a refund made outside.', $html);
        $this->assertStringContainsString('$25.00 was paid outside this site for a canceled session. Give it back, then record a refund made outside.', $html);
        $this->assertStringContainsString('$25.00 for a canceled session could not be refunded through the payment company. Refund it, or record a refund made outside.', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="itemRefund"'), 'No Refund for the payment made outside.');
        $this->assertStringNotContainsString('href="http://localhost/admin/payments/'.A::id('outside').'/refund', $html);
        $this->assertSame(3, substr_count($html, 'data-testid="itemExternalRefund"'));
        $this->assertStringContainsString('href="http://localhost/admin/payments/'.A::id('failed').'/external-refund?lines%5B'.A::id('line').'%5D=2500" data-mh-modal="" data-mh-target="'.ShowTaskList::ITEMS.'"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/payments/'.A::id('failed').'/refund?lines%5B'.A::id('line').'%5D=2500" data-mh-modal="" data-mh-target="'.ShowTaskList::ITEMS.'"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('payer').'" data-testid="itemPerson">Sample Payer</a>', $html, 'The payer\'s name leads to them.');
    }

    public function test_both_buttons_are_drawn_disabled_for_a_person_who_may_not_refund(): void
    {
        $this->signInHolding(['money.charge.view', 'money.refundOrder.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));

        $page = $this->get('/admin/task-lists/paymentsWithNoMember')->assertOk();

        self::assertControlDisabled($page, 'itemRefund');
        self::assertControlDisabled($page, 'itemExternalRefund');
        $this->assertControlsDisabledNotLeftOut('/admin/task-lists/paymentsWithNoMember', [PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView, PermissionKey::MoneyPaymentView, PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView], function (): void {
            $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));
        });
    }

    public function test_a_refund_recorded_outside_from_the_item_holds_the_amount_sends_the_lines_and_redraws_the_task_list(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('outside'), 200, self::payment('outside'));
        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('outside', 'paidExternally')]));
        $form = (string) $this->get('/admin/payments/'.A::id('outside').'/external-refund?lines['.A::id('line').']=2500')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="25\.00"/', $form);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $form);
        $this->assertStringContainsString('At most $25.00, what is owed back for the canceled session.', $form);
        $this->api->forgetResponses();
        $path = '/api/v1/payments/'.A::id('outside').'/refunds';
        $this->api->respond('POST', $path, 201, M::refund('refund', 2500));
        $this->api->respond('GET', self::ITEMS, 200, A::list([]));

        $this->call('POST', '/admin/payments/'.A::id('outside').'/external-refunds', [
            'amount' => '25.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 32),
            'itemLines' => [A::id('line') => '2500'],
        ], [], [], InPlace::fromModal(self::TASK_LIST))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::TASK_LIST);

        $sent = $this->api->callsTo('POST', $path)[0];
        $this->assertSame(['amount' => ['amount' => 2500, 'currency' => 'USD'], 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'lines' => [['lineId' => A::id('line'), 'amount' => 2500]]], $sent['body']);
        $this->assertSame(str_repeat('k', 32), $sent['headers']['Idempotency-Key']);
        $html = (string) $this->get(self::TASK_LIST, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent();
        $this->assertStringContainsString('Nothing is in this list now.', InPlace::part($html, ShowTaskList::ITEMS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Refund recorded', $html);
    }

    public function test_a_refused_refund_recorded_from_the_item_is_drawn_in_the_modal_still_holding_the_items_lines(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('outside'), 200, self::payment('outside'));
        $this->api->respond('POST', '/api/v1/payments/'.A::id('outside').'/refunds', 422, A::refusal('refundTooLarge', 'That is more than is left of the payment to refund.'));
        $form = 'http://localhost/admin/payments/'.A::id('outside').'/external-refund?lines%5B'.A::id('line').'%5D=2500';

        $this->call('POST', '/admin/payments/'.A::id('outside').'/external-refunds', [
            'amount' => '25.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('m', 32),
            'itemLines' => [A::id('line') => '2500'],
        ], [], [], InPlace::fromModal(self::TASK_LIST))->assertRedirect($form);

        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('outside', 'paidExternally')]));
        $page = (string) $this->get($form)->assertOk()->getContent();
        $this->assertStringContainsString('That is more than is left of the payment to refund.', $page);
        $this->assertStringContainsString('data-mh-modal-body', $page);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $page);
    }

    public function test_a_refund_ordered_from_the_item_holds_the_amount_asks_no_lines_and_sends_the_items(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, self::payment('failed'));
        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));
        $form = (string) $this->get('/admin/payments/'.A::id('failed').'/refund?lines['.A::id('line').']=2500')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="25\.00"/', $form);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $form);
        $this->assertStringNotContainsString('data-testid="refundLines"', $form, 'The person does not choose lines here.');
        $path = '/api/v1/payments/'.A::id('failed').'/refundOrders';
        $this->api->respond('POST', $path, 201, M::refundOrder('order'));

        $this->call('POST', '/admin/payments/'.A::id('failed').'/refund-orders', [
            'amount' => '25.00', 'reason' => 'The session was canceled.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('n', 32),
            'itemLines' => [A::id('line') => '2500'], 'lines' => [A::id('live') => '15.00'],
        ], [], [], InPlace::fromModal(self::TASK_LIST))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::ORDER_FROM_TASK_LIST);

        $this->assertSame(['amount' => ['amount' => 2500, 'currency' => 'USD'], 'reason' => 'The session was canceled.', 'lines' => [['lineId' => A::id('line'), 'amount' => 2500]]], $this->api->callsTo('POST', $path)[0]['body']);
    }

    public function test_after_a_part_refund_across_two_lines_each_form_sends_each_line_its_own_amount(): void
    {
        $this->signInHolding(self::TREASURER);
        $payment = M::payment('failed', ['amount' => M::money(5000), 'paidLines' => [M::paidLine('invoice', 'line', 2500), M::paidLine('invoice', 'other', 2500)]]);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, $payment);
        $item = ['etag' => '"r4eb557841f1b43b9baec3023e85f5a26"', ...self::item('failed', 'refundFailed'), 'refundNotMade' => ['registrationIds' => [A::id('registration')], 'owed' => M::money(3500), 'cause' => 'refundFailed',
            'lines' => [['lineId' => A::id('line'), 'owed' => M::money(1500)], ['lineId' => A::id('other'), 'owed' => M::money(2000)]]]];
        $this->api->respond('GET', self::ITEMS, 200, A::list([$item]));
        $query = 'lines%5B'.A::id('line').'%5D=1500&amp;lines%5B'.A::id('other').'%5D=2000';
        $this->assertStringContainsString('/admin/payments/'.A::id('failed').'/refund?'.$query.'"', (string) $this->get('/admin/task-lists/paymentsWithNoMember')->assertOk()->getContent());
        $form = (string) $this->get('/admin/payments/'.A::id('failed').'/refund?'.str_replace('&amp;', '&', $query))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="35\.00"/', $form);
        $sentLines = ['itemLines' => [A::id('line') => '1500', A::id('other') => '2000']];
        $wanted = [['lineId' => A::id('line'), 'amount' => 1500], ['lineId' => A::id('other'), 'amount' => 2000]];
        $this->api->respond('POST', '/api/v1/payments/'.A::id('failed').'/refundOrders', 201, M::refundOrder('order'));
        $this->api->respond('POST', '/api/v1/payments/'.A::id('failed').'/refunds', 201, M::refund('refund', 3500));

        $this->call('POST', '/admin/payments/'.A::id('failed').'/refund-orders', ['amount' => '35.00', 'reason' => 'Canceled.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('p', 32), ...$sentLines], [], [], InPlace::fromModal(self::TASK_LIST))->assertNoContent();
        $this->call('POST', '/admin/payments/'.A::id('failed').'/external-refunds', ['amount' => '35.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('q', 32), ...$sentLines], [], [], InPlace::fromModal(self::TASK_LIST))->assertNoContent();

        $this->assertSame($wanted, $this->api->callsTo('POST', '/api/v1/payments/'.A::id('failed').'/refundOrders')[0]['body']['lines'] ?? null);
        $this->assertSame($wanted, $this->api->callsTo('POST', '/api/v1/payments/'.A::id('failed').'/refunds')[0]['body']['lines'] ?? null);
    }

    public function test_the_order_s_page_opened_from_the_task_list_goes_back_to_it_and_its_confirmation_redraws_the_task_list_with_a_notice(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['paymentId' => A::id('failed')]));
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, self::payment('failed'));

        $page = (string) $this->get(self::ORDER_FROM_TASK_LIST)->assertOk()->getContent();
        $this->assertStringContainsString('href="'.self::TASK_LIST.'"', InPlace::part($page, 'refundHead'), 'The order\'s page goes back to the task list.');
        $this->assertStringNotContainsString('href="http://localhost/admin/payments/'.A::id('failed').'"', InPlace::part($page, 'refundHead'));
        $this->api->respond('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 202, M::refundOrder('order', ['state' => 'ordered']));
        $this->api->respond('GET', self::ITEMS, 200, A::list([]));

        $this->call('POST', '/admin/refund-orders/'.A::id('order').'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::pressed(ShowRefundOrder::ACTS, self::ORDER_FROM_TASK_LIST))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::TASK_LIST);

        $html = (string) $this->get(self::TASK_LIST)->assertOk()->getContent();
        $this->assertStringContainsString('Nothing is in this list now.', InPlace::part($html, ShowTaskList::ITEMS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Refund confirmed</div>', $html);
    }

    public function test_a_confirmation_from_the_task_list_given_its_reauthentication_goes_back_to_the_task_list(): void
    {
        $this->signInHolding(self::TREASURER);

        $path = '/api/v1/refundOrders/'.A::id('order').'/confirm';
        $this->api->respond('POST', $path, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', $path, 202, M::refundOrder('order', ['state' => 'ordered']));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $confirm = '/admin/refund-orders/'.A::id('order').'/confirmation';
        $this->call('POST', $confirm, ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('d', 32)], [], [], ['HTTP_REFERER' => self::ORDER_FROM_TASK_LIST])->assertRedirect(self::ORDER_FROM_TASK_LIST);
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog);
        $state = $dialog['state'];
        $this->assertIsString($state);

        $this->call('POST', $confirm, ['etag' => '"rTestTag"', Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'], [], [], ['HTTP_REFERER' => self::ORDER_FROM_TASK_LIST])
            ->assertRedirect(self::TASK_LIST);
        $this->assertCount(2, $this->api->callsTo('POST', $path));
    }

    public function test_a_refund_ordered_from_the_payment_s_page_still_goes_back_to_the_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $payment = 'http://localhost/admin/payments/'.A::id('failed');
        $this->api->respond('POST', '/api/v1/payments/'.A::id('failed').'/refundOrders', 201, M::refundOrder('order'));
        $this->call('POST', '/admin/payments/'.A::id('failed').'/refund-orders', ['etag' => '"rTestTag"', 'amount' => '15.00', 'reason' => 'Asked.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('o', 32)], [], [], InPlace::fromModal($payment))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/refund-orders/'.A::id('order').'?from='.rawurlencode('/admin/payments/'.A::id('failed')));
        $this->api->respond('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 202, M::refundOrder('order', ['state' => 'ordered']));

        $this->call('POST', '/admin/refund-orders/'.A::id('order').'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('e', 32)], [], [], InPlace::pressed(ShowRefundOrder::ACTS, 'http://localhost/admin/refund-orders/'.A::id('order')))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/refund-orders/'.A::id('order'));
    }

    public function test_an_edited_address_naming_a_live_registration_s_line_keeps_only_the_item_s_line(): void
    {
        $this->signInHolding(self::TREASURER);
        foreach (self::FORMS as $form) {
            $this->scriptEdited();
            $beside = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('line').']=2500&lines['.A::id('live').']=1500')->assertOk()->getContent();
            $this->assertHoldsTheItemsLine($beside, 2500);
            $this->scriptEdited();
            $alone = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('live').']=1500')->assertOk()->getContent();
            $this->assertPlainWithTheNotice($alone);
        }
    }

    public function test_an_edited_address_naming_another_payment_s_line_keeps_only_the_item_s_line(): void
    {
        $this->signInHolding(self::TREASURER);
        foreach (self::FORMS as $form) {
            $this->scriptEdited();
            $beside = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('line').']=2500&lines['.A::id('elsewhere').']=900')->assertOk()->getContent();
            $this->assertHoldsTheItemsLine($beside, 2500);
            $this->assertStringNotContainsString(A::id('elsewhere'), $beside);
            $this->scriptEdited();
            $alone = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('elsewhere').']=900')->assertOk()->getContent();
            $this->assertPlainWithTheNotice($alone);
        }
    }

    public function test_an_edited_address_naming_more_than_the_item_owes_holds_what_it_owes(): void
    {
        $this->signInHolding(self::TREASURER);
        foreach (self::FORMS as $form) {
            $this->scriptEdited();
            $html = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('line').']=9900')->assertOk()->getContent();
            $this->assertHoldsTheItemsLine($html, 2500);
        }
    }

    public function test_an_edited_address_naming_no_line_is_the_payment_s_plain_form(): void
    {
        $this->signInHolding(self::TREASURER);
        foreach (self::FORMS as $form) {
            $this->scriptEdited();
            $empty = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines=')->assertOk()->getContent();
            $this->assertPlainWithTheNotice($empty);
            $this->scriptEdited();
            $none = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?owed=2500')->assertOk()->getContent();
            $this->assertStringNotContainsString('name="itemLines[', $none);
            $this->assertStringNotContainsString('data-testid="itemGone"', $none, 'An address that names no item is the payment\'s own form.');
        }
    }

    public function test_the_item_s_lines_of_a_refund_no_longer_waiting_open_the_plain_form_with_the_notice(): void
    {
        $this->signInHolding(self::TREASURER);
        foreach (self::FORMS as $form) {
            $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, self::payment('failed'));
            $this->api->respond('GET', self::ITEMS, 200, A::list([]));
            $html = (string) $this->get('/admin/payments/'.A::id('failed').'/'.$form.'?lines['.A::id('line').']=2500')->assertOk()->getContent();
            $this->assertPlainWithTheNotice($html);
        }
    }

    /** Script the payment and its item for a form opened from an edited address. */
    private function scriptEdited(): void
    {
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, self::payment('failed'));
        $this->api->respond('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));
    }

    /**
     * Assert that a form holds the item's line alone, at what is given, and no other line.
     *
     * @param  string  $html  The form's page.
     * @param  int  $owed  What it holds of the line, in minor units.
     */
    private function assertHoldsTheItemsLine(string $html, int $owed): void
    {
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="'.$owed.'"', $html);
        $this->assertSame(1, substr_count($html, 'name="itemLines['), 'The item\'s line alone.');
        $this->assertStringNotContainsString('name="itemLines['.A::id('live').']"', $html);
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="'.preg_quote(number_format($owed / 100, 2), '/').'"/', $html);
        $this->assertStringNotContainsString('data-testid="itemGone"', $html);
    }

    /**
     * Assert that a form is the payment's plain form, holding no item's line, with the notice that the
     * refund is no longer waiting.
     *
     * @param  string  $html  The form's page.
     */
    private function assertPlainWithTheNotice(string $html): void
    {
        $this->assertStringNotContainsString('name="itemLines[', $html);
        $this->assertStringContainsString('data-testid="itemGone">'.RefundOfItem::GONE.'</div>', $html);
    }

    /**
     * A payment's item whose refund for a canceled session was not made, as the task list lists it: $25.00 owed
     * on the line `line`.
     *
     * @param  string  $word  The word of the payment's id, which is the item's.
     * @param  string  $cause  Why it was not given back.
     * @return array<string, mixed>
     */
    private static function item(string $word, string $cause): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r6456d6fe9ea0b2a77c5d8eaafeab7d2b"', 'taskListKey' => 'paymentsWithNoMember', 'record' => ['type' => 'payment', 'id' => A::id($word), 'etag' => '"r6456d6fe9ea0b2a77c5d8eaafeab7d2b"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null,
            'refundNotMade' => ['registrationIds' => [A::id('registration')], 'owed' => M::money(2500), 'cause' => $cause, 'lines' => [['lineId' => A::id('line'), 'owed' => M::money(2500)]]],
            'personEarning' => null,
            'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ];
    }

    /**
     * A payment of two registrations: the canceled one's line `line`, and a live one's line `live`.
     *
     * @param  string  $word  The word of its id.
     * @return array<string, mixed>
     */
    private static function payment(string $word): array
    {
        return M::payment($word, ['amount' => M::money(4000), 'paidLines' => [M::paidLine('invoice', 'live', 1500), M::paidLine('invoice', 'line', 2500)]]);
    }
}
