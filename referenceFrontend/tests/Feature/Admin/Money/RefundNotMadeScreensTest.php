<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Middleware\AnswerModal;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * A refund for a canceled event that was not made, on the treasurer's queue of payments with no member
 * (docs/design.md EVT-8, PAY-10, QUE-2, QUE-3): the item says why, with the amount owed, and offers the
 * payment's own Refund, not for a payment made outside this site, and Record a refund made outside. Each
 * opens the payment's form in a modal holding the amount owed and the item's lines, sends the amount as
 * those lines, and a refund recorded outside redraws the queue's items in place with a notice; a refusal is
 * drawn in the modal. Both are drawn disabled for a person who may not refund.
 */
final class RefundNotMadeScreensTest extends AdminScreenTestCase
{
    /** What a treasurer holds. */
    private const array TREASURER = ['money.payment.list', 'money.payment.view', 'money.payment.refund', 'money.dispute.view', 'members.person.view'];

    /** The queue's page. */
    private const string QUEUE = 'http://localhost/admin/queues/paymentsWithNoMember';

    /** The queue's items, as the API lists them. */
    private const string ITEMS = '/api/v1/queues/paymentsWithNoMember/items';

    public function test_each_cause_says_why_with_the_amount_and_refund_is_not_offered_for_money_paid_outside(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed'), self::item('outside', 'paidOutside'), self::item('refused', 'refundRefused')]));

        $html = (string) $this->get('/admin/queues/paymentsWithNoMember')->assertOk()->getContent();

        $this->assertStringContainsString('The refund of $25.00 for a canceled event failed at the payment company. Refund it again, or record a refund made outside.', $html);
        $this->assertStringContainsString('$25.00 was paid outside this site for a canceled event. Give it back, then record a refund made outside.', $html);
        $this->assertStringContainsString('$25.00 for a canceled event could not be refunded through the payment company. Refund it, or record a refund made outside.', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="itemRefund"'), 'No Refund for the payment made outside.');
        $this->assertStringNotContainsString('href="http://localhost/admin/payments/'.A::id('outside').'/refund', $html);
        $this->assertSame(3, substr_count($html, 'data-testid="itemOutsideRefund"'));
        $this->assertStringContainsString('href="http://localhost/admin/payments/'.A::id('failed').'/outsideRefund?lines%5B'.A::id('line').'%5D=2500" data-mh-modal data-mh-target="'.ShowQueue::ITEMS.'"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/payments/'.A::id('failed').'/refund?lines%5B'.A::id('line').'%5D=2500" data-mh-modal data-mh-target="'.ShowQueue::ITEMS.'"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('payer').'">Sample Payer</a>', $html, 'The payer\'s name leads to them.');
    }

    public function test_both_buttons_are_drawn_disabled_for_a_person_who_may_not_refund(): void
    {
        $this->signInHolding(['money.payment.list', 'money.payment.view', 'members.person.view']);
        $this->api->answer('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));

        $page = $this->get('/admin/queues/paymentsWithNoMember')->assertOk();

        self::assertControlDisabled($page, 'itemRefund');
        self::assertControlDisabled($page, 'itemOutsideRefund');
        $this->assertControlsDisabledNotLeftOut('/admin/queues/paymentsWithNoMember', [PermissionKey::MoneyPaymentList, PermissionKey::MoneyPaymentView, PermissionKey::MembersPersonView], function (): void {
            $this->api->answer('GET', self::ITEMS, 200, A::list([self::item('failed', 'refundFailed')]));
        });
    }

    public function test_a_refund_recorded_outside_from_the_item_holds_the_amount_sends_the_lines_and_redraws_the_queue(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('outside'), 200, self::payment('outside'));
        $form = (string) $this->get('/admin/payments/'.A::id('outside').'/outsideRefund?lines['.A::id('line').']=2500')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="25\.00"/', $form);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $form);
        $this->assertStringContainsString('At most $25.00, what is owed back for the canceled event.', $form);
        $path = '/api/v1/payments/'.A::id('outside').'/outsideRefunds';
        $this->api->answer('POST', $path, 201, M::refund('refund', 2500));
        $this->api->answer('GET', self::ITEMS, 200, A::list([]));

        $this->call('POST', '/admin/payments/'.A::id('outside').'/outsideRefunds', [
            'amount' => '25.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 32),
            'itemLines' => [A::id('line') => '2500'],
        ], [], [], InPlace::fromModal(self::QUEUE))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::QUEUE);

        $sent = $this->api->callsTo('POST', $path)[0];
        $this->assertSame(['amount' => ['amount' => 2500, 'currency' => 'USD'], 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'lines' => [['lineId' => A::id('line'), 'amount' => 2500]]], $sent['body']);
        $this->assertSame(str_repeat('k', 32), $sent['headers']['Idempotency-Key']);
        $html = (string) $this->get(self::QUEUE, InPlace::read(ShowQueue::ITEMS))->assertOk()->getContent();
        $this->assertStringContainsString('Nothing is in this list now.', InPlace::part($html, ShowQueue::ITEMS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The refund made outside the system is recorded.', $html);
    }

    public function test_a_refused_refund_recorded_from_the_item_is_drawn_in_the_modal_still_holding_the_items_lines(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('outside'), 200, self::payment('outside'));
        $this->api->answer('POST', '/api/v1/payments/'.A::id('outside').'/outsideRefunds', 422, A::refusal('refundTooLarge', 'That is more than is left of the payment to refund.'));
        $form = 'http://localhost/admin/payments/'.A::id('outside').'/outsideRefund?lines%5B'.A::id('line').'%5D=2500';

        $this->call('POST', '/admin/payments/'.A::id('outside').'/outsideRefunds', [
            'amount' => '25.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash handed back.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('m', 32),
            'itemLines' => [A::id('line') => '2500'],
        ], [], [], InPlace::fromModal(self::QUEUE))->assertRedirect($form);

        $page = (string) $this->get($form)->assertOk()->getContent();
        $this->assertStringContainsString('That is more than is left of the payment to refund.', $page);
        $this->assertStringContainsString('data-mh-modal-body', $page);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $page);
    }

    public function test_a_refund_ordered_from_the_item_holds_the_amount_asks_no_lines_and_sends_the_items(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, self::payment('failed'));
        $form = (string) $this->get('/admin/payments/'.A::id('failed').'/refund?lines['.A::id('line').']=2500')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="25\.00"/', $form);
        $this->assertStringContainsString('name="itemLines['.A::id('line').']" value="2500"', $form);
        $this->assertStringNotContainsString('data-testid="refundLines"', $form, 'The person does not choose lines here.');
        $path = '/api/v1/payments/'.A::id('failed').'/refundOrders';
        $this->api->answer('POST', $path, 201, M::refundOrder('order'));

        $this->call('POST', '/admin/payments/'.A::id('failed').'/refundOrders', [
            'amount' => '25.00', 'reason' => 'The event was canceled.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('n', 32),
            'itemLines' => [A::id('line') => '2500'], 'lines' => [A::id('live') => '15.00'],
        ], [], [], InPlace::fromModal(self::QUEUE))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/refundOrders/'.A::id('order'));

        $this->assertSame(['amount' => ['amount' => 2500, 'currency' => 'USD'], 'reason' => 'The event was canceled.', 'lines' => [['lineId' => A::id('line'), 'amount' => 2500]]], $this->api->callsTo('POST', $path)[0]['body']);
    }

    public function test_after_a_part_refund_across_two_lines_each_form_sends_each_line_its_own_amount(): void
    {
        $this->signInHolding(self::TREASURER);
        $payment = M::payment('failed', ['amount' => M::money(5000), 'paidLines' => [M::paidLine('invoice', 'line', 2500), M::paidLine('invoice', 'other', 2500)]]);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('failed'), 200, $payment);
        $item = [...self::item('failed', 'refundFailed'), 'refundNotMade' => ['registrationIds' => [A::id('registration')], 'owed' => M::money(3500), 'cause' => 'refundFailed',
            'lines' => [['lineId' => A::id('line'), 'owed' => M::money(1500)], ['lineId' => A::id('other'), 'owed' => M::money(2000)]]]];
        $this->api->answer('GET', self::ITEMS, 200, A::list([$item]));
        $query = 'lines%5B'.A::id('line').'%5D=1500&amp;lines%5B'.A::id('other').'%5D=2000';
        $this->assertStringContainsString('/admin/payments/'.A::id('failed').'/refund?'.$query.'"', (string) $this->get('/admin/queues/paymentsWithNoMember')->assertOk()->getContent());
        $form = (string) $this->get('/admin/payments/'.A::id('failed').'/refund?'.str_replace('&amp;', '&', $query))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="35\.00"/', $form);
        $sentLines = ['itemLines' => [A::id('line') => '1500', A::id('other') => '2000']];
        $wanted = [['lineId' => A::id('line'), 'amount' => 1500], ['lineId' => A::id('other'), 'amount' => 2000]];
        $this->api->answer('POST', '/api/v1/payments/'.A::id('failed').'/refundOrders', 201, M::refundOrder('order'));
        $this->api->answer('POST', '/api/v1/payments/'.A::id('failed').'/outsideRefunds', 201, M::refund('refund', 3500));

        $this->call('POST', '/admin/payments/'.A::id('failed').'/refundOrders', ['amount' => '35.00', 'reason' => 'Canceled.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('p', 32), ...$sentLines], [], [], InPlace::fromModal(self::QUEUE))->assertNoContent();
        $this->call('POST', '/admin/payments/'.A::id('failed').'/outsideRefunds', ['amount' => '35.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('q', 32), ...$sentLines], [], [], InPlace::fromModal(self::QUEUE))->assertNoContent();

        $this->assertSame($wanted, $this->api->callsTo('POST', '/api/v1/payments/'.A::id('failed').'/refundOrders')[0]['body']['lines'] ?? null);
        $this->assertSame($wanted, $this->api->callsTo('POST', '/api/v1/payments/'.A::id('failed').'/outsideRefunds')[0]['body']['lines'] ?? null);
    }

    /**
     * A payment's item whose refund for a canceled event was not made, as the queue lists it: $25.00 owed
     * on the line `line`.
     *
     * @param  string  $word  The word of the payment's id, which is the item's.
     * @param  string  $cause  Why it was not given back.
     * @return array<string, mixed>
     */
    private static function item(string $word, string $cause): array
    {
        return [
            'id' => A::id($word), 'queueKey' => 'paymentsWithNoMember', 'record' => ['type' => 'payment', 'id' => A::id($word)],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'takenBy' => null, 'takenAt' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'held' => null, 'teachingOffer' => null, 'instructorApplication' => null,
            'refundNotMade' => ['registrationIds' => [A::id('registration')], 'owed' => M::money(2500), 'cause' => $cause, 'lines' => [['lineId' => A::id('line'), 'owed' => M::money(2500)]]],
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
