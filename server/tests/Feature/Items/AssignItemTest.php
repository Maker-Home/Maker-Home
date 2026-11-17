<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemTakenBy;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;

/**
 * Assigning an extra item (docs/design.md SVC-2, D197): assignItem asks a recent reauthentication; charged, it
 * asks the permission to charge every record and records the charge under the admin; without charge it
 * asks the permission to waive an amount and a reason, and raises no invoice; an item only admins give
 * is given; a person the admin may not be given is `unknownReference` as one not on file; and a repeat
 * with the same key assigns nothing more.
 */
final class AssignItemTest extends RecurringItemsTestCase
{
    public function test_an_admin_assigns_an_item_charged_to_the_payer_and_is_named_on_the_charge(): void
    {
        $member = $this->member();
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign);
        $this->items->unit($item);
        [$admin, $as] = $this->signedIn([Permission::MembersRecurringItemAssign, Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MoneyAccountView]);
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
        $body = ['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id];

        $response = $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('recurringItem.holder.id', $member->public_id)->assertJsonPath('recurringItem.assignedWithoutCharge', false)->assertJsonPath('charge.state', 'ordered');
        $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertJsonPath('recurringItem.id', $response->json('recurringItem.id'));

        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
        $this->assertFalse($charge->payer_present);
        $this->assertSame($admin->id, $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->value('assigned_by_person_id'));
        $this->assertContains(['recent', 'assignItem', []], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
    }

    public function test_an_item_given_without_charge_asks_the_permission_to_waive_and_a_reason_and_raises_no_invoice(): void
    {
        $member = $this->member(null);
        $item = $this->items->item(numbered: false);
        $term = $this->yearly($item);
        [, $charging] = $this->signedIn([Permission::MembersRecurringItemAssign, Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView]);
        [, $waiving] = $this->signedIn([Permission::MembersRecurringItemAssign, Permission::MoneyInvoiceAdjust, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $free = ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'];

        $this->callOperation('POST', '/api/v1/recurringItems', $free, $charging)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.adjust');
        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true], $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'reason' => 'No.'], $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $waiving)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());

        $response = $this->callOperation('POST', '/api/v1/recurringItems', $free, $waiving)->assertStatus(202)
            ->assertJsonPath('charge', null)->assertJsonPath('recurringItem.assignedWithoutCharge', true)->assertJsonPath('recurringItem.assignmentReason', 'Materials for a class.')
            ->assertJsonPath('recurringItem.state', 'active');

        $holding = $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->sole();
        $this->assertSame(1, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->whereNull('invoice_line_id')->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertNotNull($response->json('recurringItem.paidThrough'));
    }

    public function test_a_person_the_caller_may_not_be_given_is_an_unknown_reference_as_one_not_on_file(): void
    {
        $member = $this->member();
        $term = $this->yearly($this->items->item(numbered: false));
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MembersRecurringItemAssign]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z'), 'permissions' => [Permission::MembersRecurringItemAssign->value]], $admin)
            ->assertStatus(201)->json('key');
        $blind = ['MH-Integration-Key' => (string) $key];

        $hidden = $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $this->unknownId()->value, 'itemPriceId' => $term->public_id], $blind)->assertStatus(422);

        $this->assertSame($unknown->json('error'), $hidden->json('error'));
        $this->callOperation('POST', '/api/v1/recurringItems', ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'unitId' => 'x'], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }
}
