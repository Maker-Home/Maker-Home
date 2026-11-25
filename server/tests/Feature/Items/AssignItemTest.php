<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemTakenBy;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Assigning an extra item (docs/design.md SVC-2, D197): assignItem asks a recent reauthentication; charged, it
 * asks the permission to charge every record and records the charge under the admin; without charge it
 * asks the permission to waive an amount and a reason, and raises no invoice; an item only admins give
 * is given; a person the admin may not be given is `unknownReference` as one not on file; and a repeat
 * with the same key assigns nothing more. A key alone given the permissions assigns and charges as an admin
 * does, the holding and its charge naming the key and no person, and is refused while the key's column is
 * pending.
 */
final class AssignItemTest extends RecurringItemsTestCase
{
    public function test_an_admin_assigns_an_item_charged_to_the_payer_and_is_named_on_the_charge(): void
    {
        $member = $this->member();
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign);
        $this->items->unit($item);
        [$admin, $as] = $this->signedIn([Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $headers);

        $response = $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('recurringItem.holder.id', $member->public_id)->assertJsonPath('recurringItem.assignedWithoutCharge', false)->assertJsonPath('charge.state', 'ordered');
        $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertJsonPath('recurringItem.id', $response->json('recurringItem.id'));

        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
        $this->assertFalse($charge->payer_present);
        $this->assertSame([$admin->id, null], [$this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->value('assigned_by_person_id'), $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->value('assigned_by_integration_key_id')]);
        $this->assertContains(['recent', 'assignItem', []], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
    }

    public function test_a_key_alone_assigns_an_item_charged_to_the_payer_and_the_holding_and_the_charge_name_the_key(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign);
        $this->items->unit($item);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        $headers = KeysAlone::headers($made);
        $body = $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], $headers);

        $response = $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->callOperation('POST', '/api/v1/recurringItems', $body, $headers)->assertStatus(202)->assertJsonPath('recurringItem.id', $response->json('recurringItem.id'));

        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertSame([null, $made->key->id], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id]);
        $holding = $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->sole();
        $this->assertSame([null, $made->key->id], [$holding->assigned_by_person_id, $holding->assigned_by_integration_key_id]);
        KeyColumnChecks::assertHeld($this, $this->app, 'recurring_items', $holding->id, 'assigned', $member->id);
        $entry = DB::table('audit_entries')->where('record_public_id', $holding->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id], [$entry->actor_type, $entry->actor_integration_key_id]);
    }

    public function test_while_the_keys_column_is_pending_a_key_is_refused_an_assignment(): void
    {
        $this->freezeTime();
        $member = $this->member();
        $item = $this->items->item(takenBy: ItemTakenBy::AdminsAssign);
        $this->items->unit($item);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE recurring_items DROP COLUMN assigned_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $this->yearly($item)->public_id], KeysAlone::headers($made)), KeysAlone::headers($made))->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't assign items with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_an_item_given_without_charge_asks_the_permission_to_waive_and_a_reason_and_raises_no_invoice(): void
    {
        $member = $this->member(null);
        $item = $this->items->item(numbered: false);
        $term = $this->yearly($item);
        [, $charging] = $this->signedIn([Permission::MembersRecurringItemCreate, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $waiving] = $this->signedIn([Permission::MembersRecurringItemCreate, Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $free = ['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'];

        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment($free, $charging), $charging)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoiceAdjustment.create');
        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'withoutCharge' => true], $waiving), $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'reason' => 'No.'], $waiving), $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $waiving), $waiving)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());

        $response = $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment($free, $waiving), $waiving)->assertStatus(202)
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
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersRecurringItemCreate]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z'), 'permissions' => [Permission::MembersRecurringItemCreate->value]], $admin)
            ->assertStatus(201)->json('key');
        $blind = ['MH-Integration-Key' => (string) $key];

        $hidden = $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id], $blind), $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $this->unknownId()->value, 'itemPriceId' => $term->public_id], $blind), $blind)->assertStatus(422);

        $this->assertSame($unknown->json('error'), $hidden->json('error'));
        $this->callOperation('POST', '/api/v1/recurringItems', $this->shownAssignment(['personId' => $member->public_id, 'itemPriceId' => $term->public_id, 'unitId' => 'x'], $admin), $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }
}
