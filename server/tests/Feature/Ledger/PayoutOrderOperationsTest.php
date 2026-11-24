<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Services\Permissions\PermissionFunction;
use App\Support\ActedBy;
use App\Support\Ledger\LedgerSettings;
use App\Support\Refusal;
use Tests\Support\Api\HidingPermissionAnswer;

/**
 * Reading one order to pay credit out and listing a person's (docs/design.md PAY-41, SEC-10, R129): each
 * asks the permission to pay credit out, says whether the order was confirmed, is waiting, or has lapsed
 * once it is older than the setting's days unconfirmed, worked out when it is read; a payer the caller may
 * not be given is answered as an id that names nothing; and nothing is stored along the way.
 */
final class PayoutOrderOperationsTest extends LedgerTestCase
{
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

    public function test_a_member_without_the_permission_is_refused_and_a_payer_the_caller_may_not_be_given_is_answered_as_an_unknown_id(): void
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
        foreach ([VisibilityClass::Name, VisibilityClass::Money] as $class) {
            $hidden = $this->people->person();
            $hiddenOrder = $this->order($hidden, 100, $admin);
            $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
            $hiding->hide($hidden->publicId(), $class);
            $this->app->instance(PermissionAnswer::class, $hiding);

            $read = $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$hiddenOrder->public_id, headers: $as);
            $unknownRead = $this->callOperation('GET', '/api/v1/creditPayoutOrders/'.$this->unknownId()->value, headers: $as);
            $list = $this->callOperation('GET', '/api/v1/people/'.$hidden->public_id.'/creditPayoutOrders', headers: $as);
            $unknownList = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/creditPayoutOrders', headers: $as);

            $this->assertSame($unknownRead->assertStatus(404)->getContent(), $read->getContent(), $class->value);
            $this->assertSame($unknownList->assertStatus(404)->getContent(), $list->getContent(), $class->value);
            $this->app->forgetInstance(PermissionAnswer::class);
        }
    }

    /**
     * An admin who may pay credit out and be given every payer.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function admin(): array
    {
        return $this->signedIn([Permission::MoneyAccountPayOutCredit, Permission::MoneyCreditPayoutOrderConfirm, Permission::MoneyCreditPayoutOrderView, Permission::MoneyPaymentReleaseCredit, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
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
        $order = $this->ledger()->orderPayout($payer, $this->ledgerRows->money($amount), LedgerOutsideMethod::Transfer, null, ActedBy::person($by));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);

        return $order;
    }
}
