<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PaymentReports\ListRefundOrdersRequest;
use App\Models\PaymentReports\RefundOrder;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * listRefundOrders through the whole API layer (docs/design.md PAY-10, PAY-16, SEC-10, R129, R637): an
 * admin lists the orders to give money back the newest first, each as its read gives it, kept to some
 * states, a lapsed order told from one still awaiting its confirmation as its read tells it, and to those
 * stuck or not; a refund is stuck only once it is sent or pending past the setting's age since it was
 * first sent, and not at that age to the second; the list is refused to a member and to a caller who may
 * not see every payer's name, and an undeclared field or a state that is none is refused; and no answer
 * may be stored.
 */
final class RefundOrderListTest extends PaymentReportsTestCase
{
    public function test_an_admin_lists_refund_orders_newest_first_by_state_and_a_refund_is_stuck_only_past_the_age(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $lapsed = $this->ordered($paid['payment'], 100);
        $this->travel(PaymentReportsSettings::DEFAULT_REFUND_ORDER_DAYS + 1)->days();
        $waiting = $this->ordered($paid['payment'], 200);
        $sent = $this->confirmed($paid['payment'], 700);
        $this->work();
        $first = $this->fresh($sent)->first_sent_at;
        $this->assertNotNull($first);
        $mine = [$lapsed, $waiting, $sent];
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $all = $this->ours($this->list('', $as)->assertHeader('Cache-Control', 'no-store'), $mine);
        $this->assertSame([$sent->public_id, $waiting->public_id, $lapsed->public_id], array_column($all, 'id'), 'The newest first.');
        $this->assertSame(['pending', 'awaitingConfirmation', 'lapsed'], array_column($all, 'state'));
        $this->assertSame([false, false, false], array_column($all, 'stuck'));
        $this->assertSame(['amount' => 700, 'currency' => self::CURRENCY], ApiTestCase::withoutTags($all[0]['amount']));
        $this->assertSame($paid['payer']->public_id, $all[0]['payer']['id']);
        $this->assertSame([$lapsed->public_id], array_column($this->ours($this->list('?state=lapsed', $as), $mine), 'id'));
        $this->assertSame([$waiting->public_id], array_column($this->ours($this->list('?state=awaitingConfirmation', $as), $mine), 'id'));
        $this->assertSame([$sent->public_id, $lapsed->public_id], array_column($this->ours($this->list('?state=pending,lapsed', $as), $mine), 'id'));

        $this->travelTo($first->addSeconds(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS));
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([], $this->ours($this->list('?stuck=true', $as), $mine), 'Not stuck at the age, to the second.');

        $this->travelTo($first->addSeconds(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1));
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $stuck = $this->ours($this->list('?stuck=true', $as), $mine);
        $this->assertSame([$sent->public_id], array_column($stuck, 'id'));
        $this->assertTrue($stuck[0]['stuck']);
        $this->assertSame([$waiting->public_id, $lapsed->public_id], array_column($this->ours($this->list('?stuck=false', $as), $mine), 'id'));
        $this->callOperation('GET', '/api/v1/refundOrders/'.$sent->public_id, headers: $as)->assertStatus(200)->assertJsonPath('stuck', true);
    }

    public function test_a_member_a_caller_who_may_not_see_every_payer_and_input_the_list_does_not_take_are_refused(): void
    {
        [, $member] = $this->signedIn();
        [, $noNames] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView]);
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->list('', $member)->assertStatus(403)->assertJsonPath('error.permission', 'money.payment.list');
        $this->list('', $noNames)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->list('?undeclared=1', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->list('?state=lapsed,given', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->list('?stuck=yes', $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    /**
     * One page of the orders, as large as a page may be.
     *
     * @param  string  $query  The filters, from `?`; empty for none.
     * @param  array<string, string>  $headers  Who calls.
     * @return TestResponse<Response>
     */
    private function list(string $query, array $headers): TestResponse
    {
        $response = $this->callOperation('GET', '/api/v1/refundOrders'.($query === '' ? '?' : $query.'&').'limit=200', headers: $headers);
        $this->app->forgetInstance(ListRefundOrdersRequest::class);

        return $response;
    }

    /**
     * The items of a list that are among some orders, in the list's order.
     *
     * @param  TestResponse<Response>  $response  The list's answer.
     * @param  list<RefundOrder>  $orders  The orders this test made.
     * @return list<array<string, mixed>>
     */
    private function ours(TestResponse $response, array $orders): array
    {
        $ids = array_map(static fn (RefundOrder $order): string => $order->public_id, $orders);
        $items = (array) $response->assertStatus(200)->json('items');

        return array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && in_array($item['id'] ?? null, $ids, true)));
    }
}
