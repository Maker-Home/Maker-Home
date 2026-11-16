<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Enums\Services\ServiceTakenBy;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;

/**
 * Assigning an extra service (docs/design.md SVC-2, D197): assignService asks a recent reauthentication; charged, it
 * asks the permission to charge every record and records the charge under the admin; without charge it
 * asks the permission to waive an amount and a reason, and raises no invoice; a service only admins give
 * is given; a person the admin may not be given is `unknownReference` as one not on file; and a repeat
 * with the same key assigns nothing more.
 */
final class AssignServiceTest extends ServiceHoldingsTestCase
{
    public function test_an_admin_assigns_a_service_charged_to_the_payer_and_is_named_on_the_charge(): void
    {
        $member = $this->member();
        $service = $this->services->service(takenBy: ServiceTakenBy::AdminsAssign);
        $this->services->unit($service);
        [$admin, $as] = $this->signedIn([Permission::MembersServiceHoldingAssign, Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MoneyAccountView]);
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
        $body = ['personId' => $member->public_id, 'serviceTermId' => $this->yearly($service)->public_id];

        $response = $this->callOperation('POST', '/api/v1/serviceHoldings', $body, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('holding.holder.id', $member->public_id)->assertJsonPath('holding.assignedWithoutCharge', false)->assertJsonPath('charge.state', 'ordered');
        $this->callOperation('POST', '/api/v1/serviceHoldings', $body, $headers)->assertStatus(202)->assertJsonPath('holding.id', $response->json('holding.id'));

        $charge = $this->stored(Charge::class)->where('person_id', $member->id)->sole();
        $this->assertSame($admin->id, $charge->ordered_by_person_id);
        $this->assertFalse($charge->payer_present);
        $this->assertSame($admin->id, $this->stored(ServiceHolding::class)->where('public_id', $response->json('holding.id'))->value('assigned_by_person_id'));
        $this->assertContains(['recent', 'assignService', []], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1], $asked[2]], $this->reauthentications->asked));
    }

    public function test_a_service_given_without_charge_asks_the_permission_to_waive_and_a_reason_and_raises_no_invoice(): void
    {
        $member = $this->member(null);
        $service = $this->services->service(numbered: false);
        $term = $this->yearly($service);
        [, $charging] = $this->signedIn([Permission::MembersServiceHoldingAssign, Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView]);
        [, $waiving] = $this->signedIn([Permission::MembersServiceHoldingAssign, Permission::MoneyInvoiceAdjust, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $free = ['personId' => $member->public_id, 'serviceTermId' => $term->public_id, 'withoutCharge' => true, 'reason' => 'Materials for a class.'];

        $this->callOperation('POST', '/api/v1/serviceHoldings', $free, $charging)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.adjust');
        $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $member->public_id, 'serviceTermId' => $term->public_id, 'withoutCharge' => true], $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $member->public_id, 'serviceTermId' => $term->public_id, 'reason' => 'No.'], $waiving)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $member->public_id, 'serviceTermId' => $term->public_id], $waiving)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');
        $this->assertSame(0, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());

        $response = $this->callOperation('POST', '/api/v1/serviceHoldings', $free, $waiving)->assertStatus(202)
            ->assertJsonPath('charge', null)->assertJsonPath('holding.assignedWithoutCharge', true)->assertJsonPath('holding.assignmentReason', 'Materials for a class.')
            ->assertJsonPath('holding.state', 'active');

        $holding = $this->stored(ServiceHolding::class)->where('public_id', $response->json('holding.id'))->sole();
        $this->assertSame(1, $this->stored(ServiceHoldingPeriod::class)->where('service_holding_id', $holding->id)->whereNull('invoice_line_id')->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertNotNull($response->json('holding.paidThrough'));
    }

    public function test_a_person_the_caller_may_not_be_given_is_an_unknown_reference_as_one_not_on_file(): void
    {
        $member = $this->member();
        $term = $this->yearly($this->services->service(numbered: false));
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MembersServiceHoldingAssign]);
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z'), 'permissions' => [Permission::MembersServiceHoldingAssign->value]], $admin)
            ->assertStatus(201)->json('key');
        $blind = ['MH-Integration-Key' => (string) $key];

        $hidden = $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $member->public_id, 'serviceTermId' => $term->public_id], $blind)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $unknown = $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $this->unknownId()->value, 'serviceTermId' => $term->public_id], $blind)->assertStatus(422);

        $this->assertSame($unknown->json('error'), $hidden->json('error'));
        $this->callOperation('POST', '/api/v1/serviceHoldings', ['personId' => $member->public_id, 'serviceTermId' => $term->public_id, 'unitId' => 'x'], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->assertSame(0, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
    }
}
