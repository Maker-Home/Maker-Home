<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Enums\Catalogue\Permission;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Services\ServiceTakenBy;
use App\Jobs\Services\SendServiceHoldingNotice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceHoldingPeriod;
use App\Services\Ledger\LedgerReader;
use App\Services\Services\ServiceHoldingNotices;
use App\Services\Services\ServiceHoldingReader;
use Illuminate\Support\Facades\DB;

/**
 * Taking an extra service (docs/design.md SVC-2, SVC-3, SVC-12; decision 11 of the plan): takeService
 * holds a free unit for the member at once and orders the charge of the days up to the next billing day to
 * the saved method of the person who pays; a repeat with the same key takes nothing more; the charge
 * recorded paid records the span; a charge that fails undoes the take, frees the unit and voids the line,
 * with no case opened; a take refused part way leaves no holding, invoice, charge, job or hook; a take
 * priced at nothing orders no charge; and the operation answers what it declares.
 */
final class TakeServiceTest extends ServiceHoldingsTestCase
{
    public function test_a_member_takes_a_service_its_unit_is_held_and_its_charge_is_ordered_once(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $service = $this->services->service(yearly: 3650);
        $first = $this->services->unit($service);
        $term = $this->yearly($service);
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/serviceHoldings';

        $response = $this->callOperation('POST', $path, ['serviceTermId' => $term->public_id], $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['holding', 'charge'], array_keys((array) $response->json()));
        $response->assertJsonPath('holding.holder.id', $member->public_id)->assertJsonPath('holding.payer.id', $member->public_id)
            ->assertJsonPath('holding.unit.id', $first->public_id)->assertJsonPath('holding.state', 'active')->assertJsonPath('holding.paidThrough', null)
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.payer.id', $member->public_id);
        $this->assertGreaterThan(0, $response->json('charge.amount.amount'));
        $this->assertLessThanOrEqual(3650, $response->json('charge.amount.amount'));
        $this->callOperation('POST', $path, ['serviceTermId' => $term->public_id], $headers)->assertStatus(202)->assertJsonPath('holding.id', $response->json('holding.id'));
        $this->assertSame(1, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertTrue($this->stored(Charge::class)->where('person_id', $member->id)->sole()->payer_present);
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('freeUnits'), 'The unit is held from the moment the charge is ordered.');

        $this->work();

        $holding = $this->stored(ServiceHolding::class)->where('public_id', $response->json('holding.id'))->sole();
        $period = $this->stored(ServiceHoldingPeriod::class)->where('service_holding_id', $holding->id)->sole();
        $this->assertSame($this->fixture->day(0), $period->starts_on);
        $this->assertSame(1, $this->hooksOfHolding('service.started', $holding->public_id));
        $this->assertSame(0, $this->hooksOfHolding('service.renewed', $holding->public_id));
        $this->callOperation('GET', '/api/v1/serviceHoldings/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'active')->assertJsonPath('paidThrough', $period->ends_on)->assertHeader('Cache-Control', 'no-store');
        $this->assertContains(ServiceHoldingNotices::UNIT_ASSIGNED, $this->noticesFor($holding->public_id));
    }

    public function test_a_charge_that_fails_undoes_the_take_frees_the_unit_and_voids_its_line(): void
    {
        $member = $this->member('neverWorks');
        $service = $this->services->service();
        $unit = $this->services->unit($service);

        $taken = $this->holdings->taken($member, $this->yearly($service));
        $this->assertInstanceOf(Charge::class, $taken->charge);
        $this->assertNotSame([], $this->app->make(ServiceHoldingReader::class)->heldUnitKeys([$unit->id]));

        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($taken->charge->id)->sole()->state);
        $holding = $this->stored(ServiceHolding::class)->whereKey($taken->holding->id)->sole();
        $this->assertNotNull($holding->undone_at);
        $this->assertSame([], $this->app->make(ServiceHoldingReader::class)->heldUnitKeys([$unit->id]), 'A take undone frees its unit at once.');
        $this->assertSame(0, $this->stored(ServiceHoldingPeriod::class)->where('service_holding_id', $holding->id)->count());
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->sole();
        $line = $this->linesOf($invoice)[0];
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed for a service never held.');
        $this->assertSame(0, DB::table('hook_outbox')->where('name', 'recoveryCase.opened')->whereRaw("ids->>'personId' = ?", [$member->public_id])->count());
        $this->assertSame([], $this->noticesFor($holding->public_id), 'A take undone tells nothing of a take.');
    }

    public function test_a_take_refused_part_way_writes_nothing_and_the_unit_stays_free(): void
    {
        $member = $this->member(null);
        [, $as] = $this->signedIn(person: $member);
        $service = $this->services->service();
        $this->services->unit($service);
        $holdings = $this->stored(ServiceHolding::class)->count();
        $invoices = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count();
        $hooks = DB::table('hook_outbox')->count();
        $jobs = DB::table('jobs')->count();

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldings', ['serviceTermId' => $this->yearly($service)->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame($holdings, $this->stored(ServiceHolding::class)->count());
        $this->assertSame($invoices, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame($hooks, DB::table('hook_outbox')->count());
        $this->assertSame($jobs, DB::table('jobs')->count());
        $this->assertSame(1, $this->callOperation('GET', '/api/v1/services/'.$service->public_id)->json('freeUnits'));
    }

    public function test_a_take_priced_at_nothing_orders_no_charge_and_is_paid_at_once(): void
    {
        $member = $this->member(null);
        $service = $this->services->service(yearly: 0, numbered: false);

        $taken = $this->holdings->taken($member, $this->yearly($service));

        $this->assertNull($taken->charge);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(ServiceHoldingPeriod::class)->where('service_holding_id', $taken->holding->id)->whereNull('invoice_line_id')->count());
        $this->assertSame(1, $this->hooksOfHolding('service.started', $taken->holding->public_id));
        $this->assertSame([ServiceHoldingNotices::TAKEN], $this->noticesFor($taken->holding->public_id));
    }

    public function test_who_may_take_and_for_whom(): void
    {
        $service = $this->services->service();
        $this->services->unit($service);
        $this->services->unit($service);
        $term = $this->yearly($service);
        $lapsed = $this->fixture->lapsed();
        $lapsedPerson = $this->stored(Person::class)->whereKey($lapsed->person_id)->sole();
        [, $asLapsed] = $this->signedIn(person: $lapsedPerson);
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $onlyAdmins = $this->yearly($this->services->service(takenBy: ServiceTakenBy::AdminsAssign, numbered: false));

        $this->callOperation('POST', '/api/v1/people/'.$lapsedPerson->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id], $asLapsed)
            ->assertStatus(422)->assertJsonPath('error.code', 'notInGoodStanding');
        $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id], $asAdult)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/serviceHoldings', ['serviceTermId' => $onlyAdmins->public_id], $asPayer)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['serviceTermId']]]);
        $this->assertSame(0, $this->stored(ServiceHolding::class)->whereIn('holder_person_id', [$lapsedPerson->id, $family['adult']->id])->count());

        $taken = $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id], $asPayer)->assertStatus(202)
            ->assertJsonPath('holding.holder.id', $family['adult']->public_id)->assertJsonPath('holding.payer.id', $family['payer']->public_id);
        $charge = $this->stored(Charge::class)->where('public_id', $taken->json('charge.id'))->sole();
        $this->assertSame($family['payer']->id, $charge->person_id);
        $this->assertNull($charge->ordered_by_person_id, 'The payer orders a charge of their own method.');
    }

    public function test_an_admin_takes_nothing_for_a_member_through_the_member_s_own_operation(): void
    {
        $member = $this->member();
        $service = $this->services->service(numbered: false);
        [, $as] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersServiceHoldingAssign]);

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldings', ['serviceTermId' => $this->yearly($service)->public_id], $as)->assertStatus(404);

        $this->assertSame(0, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_another_person_is_not_found_an_undeclared_field_is_refused_and_a_key_is_required(): void
    {
        $member = $this->member();
        $service = $this->services->service(numbered: false);
        $term = $this->yearly($service);
        [, $other] = $this->signedIn();
        [, $own] = $this->signedIn(person: $member);

        $notFound = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id], $other)->assertStatus(404);
        $this->assertSame($notFound->getContent(), $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/serviceHoldings', ['serviceTermId' => $term->public_id], $other)->assertStatus(404)->getContent());
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldingPreviews', ['serviceTermId' => $term->public_id], $other)->assertStatus(404);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id, 'unitId' => 'x'], $own)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->freshKeyForEachWrite = false;
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldings', ['serviceTermId' => $term->public_id], $own)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->assertSame(0, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_a_preview_prices_the_days_up_to_the_next_billing_day_and_writes_nothing(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $service = $this->services->service(yearly: 3650);
        $this->services->unit($service);
        $entries = $this->auditEntries();

        $preview = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/serviceHoldingPreviews', ['serviceTermId' => $this->yearly($service)->public_id], $as)
            ->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['startsOn', 'endsOn', 'priceBeforeTax', 'tax', 'total', 'charges', 'freeUnits'], array_keys((array) $preview->json()));
        $preview->assertJsonPath('startsOn', $this->fixture->day(0))->assertJsonPath('charges', true)->assertJsonPath('freeUnits', 1)->assertJsonPath('total.currency', 'USD');
        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame(0, $this->stored(ServiceHolding::class)->where('holder_person_id', $member->id)->count());
    }

    /**
     * The notices of holdings on the job queue about one holding, by key.
     *
     * @param  string  $holdingId  The holding's public id.
     * @return list<string>
     */
    private function noticesFor(string $holdingId): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendServiceHoldingNotice::class]]) : null;
            if ($sent instanceof SendServiceHoldingNotice && $sent->holdingId === $holdingId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }
}
