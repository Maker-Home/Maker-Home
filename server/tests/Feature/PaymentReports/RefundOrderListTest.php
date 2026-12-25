<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Refunds\ListRefundOrdersRequest;
use App\Models\PaymentReports\RefundOrder;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;

/**
 * listRefundOrders through the whole API layer: the orders newest first, kept to some states and to those stuck or not,
 * refused to a caller who may not see every payer's name (PAY-10, PAY-16, SEC-10).
 */
final class RefundOrderListTest extends PaymentReportsTestCase
{
    use CountsStatements;

    public function test_a_page_of_four_orders_of_four_payers_costs_the_statements_of_one(): void
    {
        $this->confirmed($this->paid()['payment'], 300);
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);
        // The list is newest first, so the page holds the test's own orders alone.
        $page = fn (int $limit): \Closure => function () use ($limit, $as): TestResponse {
            $response = $this->callOperation('GET', '/api/v1/refundOrders?limit='.$limit, headers: $as)->assertStatus(200);
            $this->app->forgetInstance(ListRefundOrdersRequest::class);

            return $response;
        };
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));
        foreach (range(2, 4) as $number) {
            $this->confirmed($this->paid()['payment'], 100 * $number);
        }

        $items = (array) $page(4)()->json('items');
        $this->assertCount(4, array_unique(array_column(array_column($items, 'payer'), 'id')), 'Four orders, each of a payer of their own.');
        $this->assertSame([400, 300, 200, 300], array_column(array_column($items, 'amount'), 'amount'));
        $this->assertSame($one, $this->statementCount($page(4)));
    }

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
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);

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
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);
        $this->assertSame([], $this->ours($this->list('?stuck=true', $as), $mine), 'Not stuck at the age, to the second.');

        $this->travelTo($first->addSeconds(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1));
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MoneyPaymentView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);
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
        [, $as] = $this->signedIn([Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MoneyAccountView, Permission::MembersPersonPhotoView]);

        $this->list('', $member)->assertStatus(403)->assertJsonPath('error.permission', 'money.refundOrder.view');
        $this->list('', $noNames)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->list('?undeclared=1', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->list('?state=lapsed,given', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->list('?stuck=yes', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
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
