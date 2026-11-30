<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Catalogue\Permission;
use App\Models\Billing\InvoiceRenewal;
use App\Models\Payments\Charge;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The billing tag's operations through the whole API layer (docs/design.md PAY-6, PAY-32, PAY-33, MIG-27,
 * D197, SEC-10, SEC-59, SEC-62, PRM-14, API-4): a payer reads their own account and nobody else's; the renewals expected and the runs name a
 * payer only to a caller who may be given them; an admin bills an account now with a recent reauthentication, under
 * their own name, once for a key; a key alone given the permission to charge bills it under the key's
 * name, once for a key, and one without it is refused; while the key's column is pending a key is refused
 * and an admin is not; a membership is set to renew by invoice and back; an undeclared
 * field is refused; and no answer may be stored.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BillingOperationsTest extends BillingTestCase
{
    public function test_a_payer_reads_their_own_account_and_no_one_else_s(): void
    {
        $today = $this->billingToday();
        [$payer, $as] = $this->signedIn(person: $this->payer());
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 30));
        [, $other] = $this->signedIn();

        $response = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('personId', $payer->public_id)
            ->assertJsonPath('billingDay', MembershipTermDays::monthBefore($today))
            ->assertJsonPath('things.0.forId', $membership->public_id)
            ->assertJsonPath('things.0.paidThrough', MembershipTermDays::after($today, 30))
            ->assertJsonPath('things.0.nextDueOn', MembershipTermDays::after($today, 31))
            ->assertJsonPath('things.0.renewsByInvoice', false)
            ->assertJsonPath('things.0.renewalHoldReasons', [])
            ->assertJsonPath('nextCharge.dueOn', MembershipTermDays::after($today, 31))
            ->assertJsonPath('savedMethod.lastFour', '4242')
            ->assertJsonPath('inCredit.amount', 0);
        $this->assertGreaterThan(0, $response->json('nextCharge.total.amount'));

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/account', headers: $other)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account?full=1', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    #[Group('slow')]
    public function test_the_renewals_expected_name_a_payer_only_to_a_caller_who_may_be_given_them(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $due = MembershipTermDays::after($today, 3);
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($due), MembershipTermDays::after($today, 2));
        [, $named] = $this->signedIn([Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $unnamed] = $this->signedIn([Permission::MoneyBillingRunView]);
        [, $member] = $this->signedIn();
        $query = '/api/v1/upcomingRenewals?from='.$today.'&until='.MembershipTermDays::after($today, 10);

        $items = $this->callOperation('GET', $query, headers: $named)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');
        $this->assertIsArray($items);
        $mine = array_values(array_filter($items, static fn (array $item): bool => ($item['things'][0]['forId'] ?? null) === $membership->public_id));
        $this->assertCount(1, $mine);
        $this->assertSame([$due, ['id' => $payer->public_id, 'name' => $payer->display_name], 2500], ApiTestCase::withoutTags([$mine[0]['dueOn'], $mine[0]['payer'], $mine[0]['listTotal']['amount']]));
        $this->assertArrayNotHasKey('payerPersonId', $mine[0]);
        $this->assertSame([false, []], [$mine[0]['things'][0]['renewsByInvoice'], $mine[0]['things'][0]['renewalHoldReasons']]);

        $items = $this->callOperation('GET', $query, headers: $unnamed)->assertStatus(200)->json('items');
        $this->assertIsArray($items);
        $mine = array_values(array_filter($items, static fn (array $item): bool => ($item['things'][0]['forId'] ?? null) === $membership->public_id));
        $this->assertSame(['id' => $payer->public_id, 'name' => $payer->display_name], ApiTestCase::withoutTags($mine[0]['payer']), 'A run\'s payer is named to every reader of runs.');

        $this->callOperation('GET', $query, headers: $member)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$today.'&until='.MembershipTermDays::after($today, -1), headers: $named)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$today.'&until='.MembershipTermDays::after($today, 92), headers: $named)->assertStatus(400);
        $this->callOperation('GET', $query.'&payer=1', headers: $named)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/upcomingRenewals?from='.$today.'&to='.MembershipTermDays::after($today, 10), headers: $named)->assertStatus(400);
    }

    public function test_an_admin_bills_an_account_now_under_their_own_name_once_for_a_key_and_reads_the_run(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [$admin, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MoneyBillingRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = [...$as, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value];

        $response = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('outcome', 'charged')->assertJsonPath('chargeState', 'ordered');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $headers)->assertStatus(202)->assertJsonPath('chargeId', $response->json('chargeId'));
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $as)->assertStatus(202)->assertJsonPath('chargeId', $response->json('chargeId'));

        $charge = $this->stored(Charge::class)->where('public_id', $response->json('chargeId'))->sole();
        $this->assertSame([$admin->id, false], [$charge->ordered_by_person_id, $charge->payer_present]);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertContains(['recent', 'chargeAccountNow'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));

        $this->work();
        $rows = $this->callOperation('GET', '/api/v1/billingRuns?from='.$today.'&until='.$today, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');
        $this->assertIsArray($rows);
        $mine = array_values(array_filter($rows, static fn (array $row): bool => $row['chargeId'] === $charge->public_id));
        $this->assertSame([['id' => $payer->public_id, 'name' => $payer->display_name], 'charged', 'succeeded'], ApiTestCase::withoutTags([$mine[0]['payer'], $mine[0]['outcome'], $mine[0]['chargeState']]));
        [, $unnamed] = $this->signedIn([Permission::MoneyBillingRunView]);
        $rows = $this->callOperation('GET', '/api/v1/billingRuns?from='.$today.'&until='.$today, headers: $unnamed)->assertStatus(200)->json('items');
        $this->assertIsArray($rows);
        $mine = array_values(array_filter($rows, static fn (array $row): bool => $row['chargeId'] === $charge->public_id));
        $this->assertSame(['id' => $payer->public_id, 'name' => $payer->display_name], ApiTestCase::withoutTags($mine[0]['payer']), 'A run\'s payer is named to every reader of runs.');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $as)->assertStatus(202)->assertJsonPath('chargeId', $charge->public_id)->assertJsonPath('chargeState', 'succeeded');
        $this->travel(1)->days();
        [, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
    }

    public function test_a_key_alone_bills_an_account_now_once_under_the_keys_name(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyAccountChargeDue, Permission::MoneyAccountView, Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($made);

        $response = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('outcome', 'charged');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $headers)->assertStatus(202)->assertJsonPath('chargeId', $response->json('chargeId'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->count(), 'One charge.');
        $charge = $this->stored(Charge::class)->where('public_id', $response->json('chargeId'))->sole();
        $this->assertSame([null, $made->key->id, false], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id, $charge->payer_present]);
        $entry = DB::table('audit_entries')->where('record_public_id', $charge->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
        [, $seeing] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyAccountView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $seeing)->assertStatus(200)->assertJsonPath('orderedByPersonId', null)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/charges/'.$charge->public_id, headers: $unseeing)->assertStatus(200)->assertJsonPath('orderedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_while_the_keys_column_is_pending_a_key_is_refused_and_an_admin_bills(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE charges DROP COLUMN ordered_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, KeysAlone::headers($made))->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't charge accounts with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
            $response = $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, [...$as, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(202);
            $this->assertSame($admin->id, $this->stored(Charge::class)->where('public_id', $response->json('chargeId'))->sole()->ordered_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_key_alone_that_may_run_billing_but_not_charge_is_refused_and_nothing_is_billed(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $keys] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit->value, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value]], $keys);
        $this->assertSame(201, $key->getStatusCode(), (string) $key->getContent());
        $key = $key->json('key');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, ['MH-Integration-Key' => (string) $key, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertCount(0, $this->renewals($payer), 'Nothing was invoiced.');
    }

    public function test_billing_an_account_now_needs_a_key_a_recent_reauthentication_and_a_payer_the_caller_may_be_given(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        [, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $blind] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate]);
        $this->freshKeyForEachWrite = false;

        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, [...$blind, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$this->unknownId()->value.'/account/chargeDue', null, [...$as, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', ['amount' => 1], [...$as, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', '/api/v1/people/'.$payer->public_id.'/account/chargeDue', null, [...$as, 'Idempotency-Key' => 'bill-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->count());
        $this->assertCount(0, $this->renewals($payer));
    }

    public function test_an_admin_sets_a_membership_to_renew_by_invoice_and_back(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 3));
        [, $as] = $this->signedIn([Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $member] = $this->signedIn(person: $payer);
        $path = '/api/v1/memberships/'.$membership->public_id.'/renewalByInvoice';

        $this->callOperationFromRead('PUT', $path, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $membership->public_id);
        $this->callOperationFromRead('PUT', $path, headers: $as)->assertStatus(200)->assertJsonPath('id', $membership->public_id);
        $this->assertSame(1, $this->stored(InvoiceRenewal::class)->where('membership_id', $membership->id)->count(), 'Setting it again changes nothing.');
        [, $reader] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $reader)->assertStatus(200)->assertJsonPath('things.0.renewsByInvoice', true);

        $this->callOperationFromRead('PUT', $path, headers: $member)->assertStatus(403);
        $this->callOperationFromRead('PUT', $path, ['renewsByInvoice' => false], $as)->assertStatus(400);
        $this->callOperationFromRead('PUT', '/api/v1/memberships/'.$this->unknownId()->value.'/renewalByInvoice', headers: $as)->assertStatus(404);
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('id', $membership->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $reader)->assertStatus(200)->assertJsonPath('things.0.renewsByInvoice', false);
        $this->assertSame([true, false], array_map(static fn (InvoiceRenewal $row): bool => $row->renews_by_invoice, $this->stored(InvoiceRenewal::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all()));
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', '%'.$membership->public_id.'%')->count());
    }

    public function test_a_personal_token_reads_its_own_account(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 30));
        [, $token] = $this->signedInWithPersonalToken(person: $payer);

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $token)->assertStatus(200)->assertJsonPath('personId', $payer->public_id);
    }
}
