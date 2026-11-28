<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;

/**
 * readRefundOrderNeighbors (docs/design.md ADM-1, PAY-10, PAY-16, R129, SEC-10, SEC-28): an order's place in
 * the list of orders to give money back under the list's own filters, the newest first. The orders on either
 * side are those beside it on the list's own pages, each named by what the list's row shows of it, its payer's
 * name and its amount; every type of caller the list answers steps through it; an order the filters keep out
 * holds its place; every caller the list refuses is refused in the same words and counted the same, the path's
 * order refused as reading it refuses it; and the call takes the list's filters and nothing else.
 */
final class ReadRefundOrderNeighborsTest extends PayerListNeighborsTestCase
{
    public function test_the_orders_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $payment = $this->paid([5000])['payment'];
        $made = [$this->ordered($payment, 100), $this->ordered($payment, 250), $this->ordered($payment, 1000)];
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderView, ...self::EVERY_PAYER]);

        $walked = $this->assertStepsAsListed('/api/v1/refundOrders', $this->path(...), $as, $this->ids($made), 'a viewer');

        $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), 'The newest first.');
        $name = (string) $this->callOperation('GET', '/api/v1/refundOrders?limit=1', headers: $as)->assertStatus(200)->json('items.0.payer.name');
        $placed = $this->callOperation('GET', $this->path($made[1]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame([$name.', $10.00', $name.', $1.00'], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its payer\'s name and its amount, as the list\'s row shows them.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_orders_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $payment = $this->paid([5000])['payment'];
        $made = [$this->ordered($payment, 100), $this->ordered($payment, 200), $this->ordered($payment, 300)];

        foreach ($this->callersOfTheList(Permission::MoneyRefundOrderView, Permission::MoneyRefundOrderConfirm) as $who => $headers) {
            $walked = $this->assertStepsAsListed('/api/v1/refundOrders', $this->path(...), $headers, $this->ids($made), $who);
            $this->assertSame(array_reverse($this->ids($made)), array_slice($walked, 0, 3), "{$who} steps through the orders the list gives them.");
        }
    }

    public function test_an_order_the_filters_keep_out_holds_its_place(): void
    {
        $payment = $this->paid([5000])['payment'];
        $first = $this->ordered($payment, 100);
        $sent = $this->confirmed($payment, 200);
        $last = $this->ordered($payment, 300);
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderView, ...self::EVERY_PAYER]);
        $query = '?state=awaitingConfirmation,lapsed&stuck=false';

        $walked = $this->assertStepsAsListed('/api/v1/refundOrders'.$query, fn (string $id): string => $this->path($id).$query, $as, [$first->public_id, $last->public_id], 'the orders awaiting their confirmation');
        $left = $this->callOperation('GET', $this->path($sent->public_id).$query, headers: $as)->assertStatus(200);

        $this->assertNotContains($sent->public_id, $walked);
        $this->assertSame([$last->public_id, $first->public_id, false, null], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place')], 'A confirmed order keeps its place among those awaiting their confirmation.');
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $order = $this->ordered($this->paidBy($family['payer']), 500);
        $callers = $this->callersTheListRefuses(Permission::MoneyRefundOrderView, $family['payer'], $family['adult']);

        $record = '/api/v1/refundOrders/'.$order->public_id;
        $this->assertAnsweredAsTheList('/api/v1/refundOrders', $this->path($order->public_id), $record, $callers);
        $this->assertAnsweredAsTheList('/api/v1/refundOrders?state=lapsed', $this->path($order->public_id).'?state=lapsed', $record, $callers);
        $this->callOperation('GET', $this->path($order->public_id), headers: $callers['an adult of the payer\'s household'])->assertStatus(403)->assertJsonPath('error.permission', 'money.refundOrder.view');
        $this->callOperation('GET', $this->path($order->public_id), headers: $callers['an admin who holds the list and not every payer\'s money'])->assertStatus(403)->assertJsonPath('error.permission', 'money.account.view');
        $this->callOperation('GET', $this->path($order->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_paths_order_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $order = $this->ordered($this->paid()['payment'], 100);
        foreach (['no names' => [Permission::MoneyRefundOrderView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyRefundOrderView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/refundOrders/'.$order->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($order->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the order refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_unknown_order_is_not_found_and_the_read_takes_the_lists_filters_alone(): void
    {
        $order = $this->ordered($this->paid()['payment'], 100);
        [, $as] = $this->signedIn([Permission::MoneyRefundOrderView, ...self::EVERY_PAYER]);

        $this->assertTakesOnlyTheListsFilters($this->path($order->public_id), $this->path($this->unknownId()->value), ['state' => 'lapsed,given', 'stuck' => 'yes'], $as);
    }

    /**
     * The read's path for an order.
     *
     * @param  string  $id  The order's id.
     */
    private function path(string $id): string
    {
        return '/api/v1/refundOrders/'.$id.'/neighbors';
    }

    /**
     * A payment a payer made through a charge of the fake plugin that succeeded, as {@see paid()} makes one
     * for a payer of its own.
     *
     * @param  Person  $payer  The payer.
     */
    private function paidBy(Person $payer): Payment
    {
        $this->savedFake($payer, $this->fakePlugin());
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->work();

        return $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
    }

    /**
     * The ids of some orders.
     *
     * @param  list<RefundOrder>  $orders  The orders.
     * @return list<string>
     */
    private function ids(array $orders): array
    {
        return array_map(static fn (RefundOrder $order): string => $order->public_id, $orders);
    }
}
