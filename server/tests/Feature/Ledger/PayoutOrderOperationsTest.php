<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Ledger\LedgerSettings;
use App\Support\Refusal;
use Tests\Support\Database\CountsStatements;

/**
 * Reading one order to pay credit out and listing a person's: whether it was confirmed, is waiting or has lapsed,
 * worked out when read, and a payer the caller may not be given answered as an id that names nothing (PAY-41, SEC-10).
 */
final class PayoutOrderOperationsTest extends LedgerTestCase
{
    use CountsStatements;

    /** An admin who may pay credit out and be given every payer. */
    private const array ADMIN = [Permission::MoneyCreditPayoutOrderCreate, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView, Permission::MembersPersonView];

    public function test_an_admin_reads_an_order_waiting_then_lapsed_past_the_settings_days_and_a_confirmed_one_as_confirmed(): void
    {
        [$admin, $as] = $this->admin();
        $payer = $this->people->person(name: 'Order Payer');
        $waiting = $this->order($payer, 300, $admin);
        $confirmed = $this->order($payer, 200, $admin);
        $this->assertNotInstanceOf(Refusal::class, $this->ledger()->confirmPayout($confirmed, ActedBy::person($admin)));
        $entries = $this->auditEntries();

        $read = $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$waiting->public_id, headers: $as)->assertStatus(200);
        $read->assertJsonPath('id', $waiting->public_id)->assertJsonPath('state', 'waiting')->assertJsonPath('amount.amount', 300)
            ->assertJsonPath('payer', ['id' => $payer->public_id, 'name' => 'Order Payer'])->assertJsonPath('confirmedAt', null);
        $this->assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$confirmed->public_id, headers: $as)->assertStatus(200)->assertJsonPath('state', 'confirmed');
        $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$waiting->public_id.'?undeclared=1', headers: $as)->assertStatus(400);
        $this->assertSame($entries, $this->auditEntries(), 'Reading stores nothing.');

        // A token does not live for weeks, so each moment is read by an admin signed in at that moment.
        $stateAt = function (CreditPayoutOrder $order): mixed {
            [, $now] = $this->admin();

            return $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$order->public_id, headers: $now)->assertStatus(200)->json('state');
        };
        $days = $this->settings->integer(LedgerSettings::PAYOUT_ORDER_DAYS);
        $this->travelTo($waiting->created_at->addDays($days));
        $this->assertSame('waiting', $stateAt($waiting));
        $this->travelTo($waiting->created_at->addDays($days)->addSecond());
        $this->assertSame(['lapsed', 'confirmed'], [$stateAt($waiting), $stateAt($confirmed)]);
        $this->settings->set(LedgerSettings::PAYOUT_ORDER_DAYS, $days + 5);
        $this->assertSame('waiting', $stateAt($waiting));
    }

    public function test_a_page_of_four_orders_each_ordered_and_confirmed_by_admins_of_their_own_costs_the_statements_of_one(): void
    {
        $payer = $this->people->person();
        $confirmed = function (int $amount) use ($payer): void {
            [$by] = $this->admin();
            [$confirmer] = $this->admin();
            $this->assertNotInstanceOf(Refusal::class, $this->ledger()->confirmPayout($this->order($payer, $amount, $by), ActedBy::person($confirmer)));
        };
        $confirmed(100);
        [, $as] = $this->admin();
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders?limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page(1));
        foreach (range(2, 4) as $number) {
            $confirmed(100 * $number);
        }

        $this->assertSame(['confirmed', 'confirmed', 'confirmed', 'confirmed'], array_column((array) $page(4)()->json('items'), 'state'));
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_an_admin_lists_a_persons_orders_the_newest_first_with_where_each_stands(): void
    {
        [$admin, $as] = $this->admin();
        $payer = $this->people->person();
        $first = $this->order($payer, 100, $admin);
        $second = $this->order($payer, 200, $admin);
        $this->assertNotInstanceOf(Refusal::class, $this->ledger()->confirmPayout($first, ActedBy::person($admin)));
        $this->order($this->people->person(), 300, $admin);

        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([[$second->public_id, 'waiting'], [$first->public_id, 'confirmed']], array_map(static fn (array $item): array => [$item['id'], $item['state']], $items));
        $page = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders?limit=1&cursor='.$page->json('nextCursor'), headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $first->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders?undeclared=1', headers: $as)->assertStatus(400);
    }

    public function test_a_member_without_the_permission_is_refused_and_so_is_a_payer_the_caller_may_not_be_given(): void
    {
        [$admin, $as] = $this->admin();
        $payer = $this->people->person();
        $order = $this->order($payer, 100, $admin);
        [, $member] = $this->signedIn();
        [, $own] = $this->signedIn(person: $payer);

        foreach ([$member, $own] as $headers) {
            $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$order->public_id, headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/creditPayoutOrders', headers: $headers)->assertStatus(403);
        }
        foreach ([VisibilityClass::Money] as $class) {
            $hidden = $this->people->person();
            $hiddenOrder = $this->order($hidden, 100, $admin);
            [, $blind] = $this->signedIn(array_values(array_filter(self::ADMIN, static fn (Permission $granted): bool => $granted !== $class->getVisibilityPermission())));

            $read = $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$hiddenOrder->public_id, headers: $blind);
            $list = $this->callOperation('GET', '/api/v1/people/'.$hidden->public_id.'/creditPayoutOrders', headers: $blind);
            $unknownList = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/creditPayoutOrders', headers: $blind);

            $read->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $class->getVisibilityPermission()->value);
            $this->assertSame($read->getContent(), $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$this->unknownId()->value, headers: $blind)->getContent(), $class->value);
            $this->assertSame([403, $list->getContent()], [$unknownList->getStatusCode(), $unknownList->getContent()], $class->value);
        }
    }

    /**
     * An admin who may pay credit out and be given every payer.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function admin(): array
    {
        return $this->signedIn(self::ADMIN);
    }

    /**
     * An order to pay some of a payer's credit out, the credit given first.
     *
     * @param  Person  $payer  Whose credit.
     * @param  int  $amount  How much, in minor units.
     * @param  Person  $by  The admin who orders it.
     */
    private function order(Person $payer, int $amount, Person $by): CreditPayoutOrder
    {
        $this->ledgerRows->pay($this->ledgerRows->invoice($payer, [100]), 100 + $amount);
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money($amount), LedgerExternalMethod::Transfer, null, ActedBy::person($by));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);

        return $order;
    }
}
