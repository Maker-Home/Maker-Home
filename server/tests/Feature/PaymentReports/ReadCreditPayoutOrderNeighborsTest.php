<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * readCreditPayoutOrderNeighbors (docs/design.md ADM-1, PAY-41, R129, SEC-10, SEC-28): an order to pay credit
 * out, placed in the list of its payer's orders, the newest first. The orders on either side are those beside
 * it on the list's own pages, each named by its amount; every type of caller the list answers steps through
 * it, confirmed orders and waiting ones alike, and never meets another person's; every caller the list
 * refuses is refused in the same words and counted the same; an order of another person, and one whose payer
 * the caller may not be given, is refused as reading it refuses it and as an id that names nothing; and the
 * call takes no field.
 */
final class ReadCreditPayoutOrderNeighborsTest extends PayerListNeighborsTestCase
{
    public function test_the_orders_on_either_side_are_those_beside_it_on_the_lists_own_pages_each_named_by_its_amount(): void
    {
        $payer = $this->people->person();
        $made = $this->ordersOf($payer, [100, 250, 300, 475]);
        $this->assertNotInstanceOf(Refusal::class, $this->ledger()->confirmPayout($made[1], ActedBy::person($this->people->person())));
        [, $as] = $this->signedIn([Permission::MoneyCreditPayoutOrderView, ...self::EVERY_PAYER]);

        $walked = $this->assertStepsAsListed($this->listOf($payer), fn (string $id): string => $this->path($payer, $id), $as, $this->ids($made), 'a viewer');

        $this->assertSame(array_reverse($this->ids($made)), $walked, 'The newest first, the confirmed order among the waiting ones.');
        $placed = $this->callOperation('GET', $this->path($payer, $made[2]->public_id), headers: $as)->assertStatus(200);
        $this->assertSame(['$4.75', '$2.50'], [$placed->json('previous.name'), $placed->json('next.name')], 'A neighbor is named by its amount, as the list\'s row gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $placed->json()));
    }

    public function test_for_every_type_of_caller_the_list_answers_each_orders_neighbors_are_the_rows_beside_it_and_never_another_persons(): void
    {
        $payer = $this->people->person();
        $theirs = $this->ordersOf($payer, [100, 200]);
        $this->ordersOf($this->people->person(), [150]);
        $theirs = [...$theirs, ...$this->ordersOf($payer, [300])];

        foreach ($this->callersOfTheList(Permission::MoneyCreditPayoutOrderView, Permission::MoneyCreditPayoutOrderConfirm) as $who => $headers) {
            $walked = $this->assertStepsAsListed($this->listOf($payer), fn (string $id): string => $this->path($payer, $id), $headers, $this->ids($theirs), $who);
            $this->assertSame(array_reverse($this->ids($theirs)), $walked, "{$who} steps through the one payer's orders alone.");
        }
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $family = $this->fixture->family();
        $order = $this->ordersOf($family['payer'], [400])[0];
        $callers = $this->callersTheListRefuses(Permission::MoneyCreditPayoutOrderView, $family['payer'], $family['adult']);

        $this->assertAnsweredAsTheList($this->listOf($family['payer']), $this->path($family['payer'], $order->public_id), '/api/v1/creditPayoutOrders/'.$order->public_id, $callers);
        $this->callOperation('GET', $this->path($family['payer'], $order->public_id), headers: $callers['the payer themselves'])->assertStatus(403)->assertJsonPath('error.permission', 'money.creditPayoutOrder.view');
        $this->callOperation('GET', $this->path($family['payer'], $order->public_id), headers: $callers['an admin who holds the list and not every payer\'s money'])->assertStatus(403)->assertJsonPath('error.permission', 'money.account.view');
        $this->callOperation('GET', $this->path($family['payer'], $order->public_id), headers: $callers['a personal token narrowed to reading members, of a person the list answers'])->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_paths_order_is_refused_as_reading_it_refuses_it_and_as_an_id_that_names_nothing(): void
    {
        $payer = $this->people->person();
        $order = $this->ordersOf($payer, [500])[0];
        foreach (['no names' => [Permission::MoneyCreditPayoutOrderView, Permission::MoneyAccountView], 'no money' => [Permission::MoneyCreditPayoutOrderView, Permission::MembersPersonView]] as $who => $holds) {
            [, $as] = $this->signedIn($holds);
            $before = $this->refusalsCounted();
            $read = $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$order->public_id, headers: $as)->assertStatus(403);
            $countedByRead = $this->refusalsCounted() - $before;
            $placed = $this->callOperation('GET', $this->path($payer, $order->public_id), headers: $as);
            $unknown = $this->callOperation('GET', $this->path($payer, $this->unknownId()->value), headers: $as);

            $this->assertSame($read->json(), $placed->json(), "{$who}: refused as reading the order refuses it.");
            $this->assertSame($read->json(), $unknown->json(), "{$who}: and as an id that names nothing.");
            $this->assertSame(2 * $countedByRead, $this->refusalsCounted() - $before - $countedByRead, "{$who}: each counted as reading it is.");
        }
    }

    public function test_an_order_of_another_person_is_refused_as_an_id_that_names_nothing_and_the_read_takes_no_field(): void
    {
        $payer = $this->people->person();
        $order = $this->ordersOf($payer, [500])[0];
        $other = $this->ordersOf($this->people->person(), [600])[0];
        [, $as] = $this->signedIn([Permission::MoneyCreditPayoutOrderView, ...self::EVERY_PAYER]);

        $before = $this->refusalsCounted();
        $elsewhere = $this->callOperation('GET', $this->path($payer, $other->public_id), headers: $as);
        $countedElsewhere = $this->refusalsCounted() - $before;
        $nothing = $this->callOperation('GET', $this->path($payer, $this->unknownId()->value), headers: $as)->assertStatus(404);

        $this->assertSame([$nothing->getStatusCode(), $nothing->json()], [$elsewhere->getStatusCode(), $elsewhere->json()], 'Another person\'s order is answered as an id that names nothing.');
        $this->assertSame($this->refusalsCounted() - $before - $countedElsewhere, $countedElsewhere, 'And counted as one.');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'id', 'undeclared' => '1'] as $field => $value) {
            $this->callOperation('GET', $this->path($payer, $order->public_id)."?{$field}={$value}", headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        }
    }

    public function test_a_caller_who_sees_one_payers_money_and_not_anothers_steps_through_the_first_alone(): void
    {
        $seen = $this->people->person();
        $unseen = $this->people->person();
        $theirs = $this->ordersOf($seen, [100, 200]);
        $hidden = $this->ordersOf($unseen, [300])[0];
        // The payer themselves, given the list's permission and everyone's names: their own money is theirs to see, and nobody else's.
        [, $as] = $this->signedIn([Permission::MoneyCreditPayoutOrderView, Permission::MembersPersonView], person: $seen);

        $this->assertStepsAsListed($this->listOf($seen), fn (string $id): string => $this->path($seen, $id), $as, $this->ids($theirs), 'the payer');
        $elsewhere = $this->callOperation('GET', $this->path($seen, $hidden->public_id), headers: $as);
        $nothing = $this->callOperation('GET', $this->path($seen, $this->unknownId()->value), headers: $as);
        $listed = $this->callOperation('GET', $this->listOf($unseen), headers: $as);
        $placed = $this->callOperation('GET', $this->path($unseen, $hidden->public_id), headers: $as);

        $this->assertSame([$nothing->getStatusCode(), $nothing->json()], [$elsewhere->getStatusCode(), $elsewhere->json()], 'Another payer\'s order under the seen payer\'s path is answered as an id that names nothing.');
        $this->assertSame(403, $listed->getStatusCode());
        $this->assertSame([$listed->getStatusCode(), $listed->json()], [$placed->getStatusCode(), $placed->json()], 'The unseen payer\'s place is refused as their list is.');
    }

    /**
     * The list's path for a payer.
     *
     * @param  Person  $payer  Whose orders.
     */
    private function listOf(Person $payer): string
    {
        return '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders';
    }

    /**
     * The read's path for an order of a payer's list.
     *
     * @param  Person  $payer  Whose list.
     * @param  string  $id  The order's id.
     */
    private function path(Person $payer, string $id): string
    {
        return $this->listOf($payer).'/'.$id.'/neighbors';
    }

    /**
     * Orders to pay some of a payer's credit out, made one after another, so the last is the newest, the
     * credit given first.
     *
     * @param  Person  $payer  Whose credit.
     * @param  list<int>  $amounts  How much each, in minor units.
     * @return list<CreditPayoutOrder> The oldest first.
     */
    private function ordersOf(Person $payer, array $amounts): array
    {
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [100]), 100 + array_sum($amounts));
        $by = $this->people->person();
        $made = [];
        foreach ($amounts as $amount) {
            $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money($amount), LedgerOutsideMethod::Transfer, null, ActedBy::person($by));
            $this->assertInstanceOf(CreditPayoutOrder::class, $order);
            $made[] = $order;
        }

        return $made;
    }

    /**
     * The ids of some orders.
     *
     * @param  list<CreditPayoutOrder>  $orders  The orders.
     * @return list<string>
     */
    private function ids(array $orders): array
    {
        return array_map(static fn (CreditPayoutOrder $order): string => $order->public_id, $orders);
    }
}
