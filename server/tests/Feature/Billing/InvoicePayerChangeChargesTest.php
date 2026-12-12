<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\People\HouseholdRepository;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Payments\PaymentsSettings;

/**
 * A charge of a household's invoice under way when the household's payer changes (docs/design.md MEM-2,
 * PAY-16, PAY-19, PAY-22), with the clock stopped: one not yet sent is dropped with the reason
 * `payerChanged` and ordered again on the new payer's saved method, or a case opened for the new payer
 * where they hold none, and the former payer's method is never charged for it; one already sent and taken
 * is recorded for the former payer, whose money paid the invoice, which then stays theirs, even after the
 * payer changed twice; one already sent that failed leaves the invoice owing, the new payer's.
 */
final class InvoicePayerChangeChargesTest extends BillingTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // What a membership's term paid does is the membership's own, tested with it.
        $this->swap(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->freezeTime();
    }

    public function test_an_order_not_yet_sent_is_dropped_and_ordered_again_on_the_new_payers_method(): void
    {
        ['household' => $household, 'former' => $former, 'new' => $new, 'invoice' => $invoice] = $this->household();
        $formerMethod = $this->savedFake($former, $this->plugin);
        $newMethod = $this->savedFake($new, $this->plugin);
        $ordered = $this->payments->charge($invoice, originKey: 'renewal.test.'.$invoice->public_id);

        $this->changePayer($household, $new);
        $this->work();

        $dropped = $ordered->refresh();
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::PayerChanged->value], [$dropped->state, $dropped->detail]);
        $this->assertArrayNotHasKey($ordered->public_id, $this->provider->taken, 'The former payer\'s method is not charged.');
        $again = $this->stored(Charge::class)->where('person_id', $new->id)->sole();
        $this->assertSame([PaymentsChargeState::Succeeded, $newMethod->id, 2500], [$again->state, $again->payment_method_id, $again->amount]);
        $this->assertSame(0, $this->stored(Charge::class)->where('payment_method_id', $formerMethod->id)->where('state', PaymentsChargeState::Succeeded->value)->count());
        $this->assertSame($new->id, $this->stored(Payment::class)->where('reference', $again->public_id)->sole()->payer_person_id);
        $this->assertSame($new->id, $invoice->personKey(), 'Paid by the new payer, it is theirs.');
        $this->assertSame([], $this->cases->opened);
    }

    public function test_an_order_not_yet_sent_for_a_new_payer_with_no_saved_method_opens_their_case(): void
    {
        ['household' => $household, 'former' => $former, 'new' => $new, 'invoice' => $invoice] = $this->household();
        $this->savedFake($former, $this->plugin);
        $ordered = $this->payments->charge($invoice, originKey: 'renewal.test.'.$invoice->public_id);

        $this->changePayer($household, $new);
        $this->work();

        $this->assertSame(PaymentsDropReason::PayerChanged->value, $ordered->refresh()->detail);
        $this->assertArrayNotHasKey($ordered->public_id, $this->provider->taken);
        $this->assertCount(1, $this->cases->opened);
        $opening = array_values($this->cases->opened)[0];
        $this->assertSame([$new->public_id, RecoveryCause::NoSavedMethod], [$opening->payerPersonId, $opening->cause]);
        $this->assertSame(2500, $this->app->make(LedgerReader::class)->balance($new)->owed->amount);
    }

    public function test_a_charge_sent_and_taken_before_the_change_is_the_former_payers_and_the_invoice_stays_theirs_after_two_changes(): void
    {
        ['household' => $household, 'former' => $first, 'new' => $second, 'other' => $third] = $this->household(withOther: true);
        $this->assertInstanceOf(Person::class, $third);
        $this->changePayer($household, $second);
        $invoice = $this->invoiceFor($household);
        $this->changePayer($household, $first);
        $this->savedFake($first, $this->plugin);
        $sent = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->assertSame([PaymentsChargeState::Sending, 1], [$sent->refresh()->state, $this->provider->taken[$sent->public_id] ?? 0], 'Taken at the company, and the answer lost.');

        $this->changePayer($household, $third);
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $sent->refresh()->state);
        $this->assertSame($first->id, $this->stored(Payment::class)->where('reference', $sent->public_id)->sole()->payer_person_id, 'The money a charge took is recorded for its payer, though the invoice was raised for another and is owed by a third.');
        $this->assertSame([0, $first->id], [$this->app->make(LedgerReader::class)->view($invoice)->owed(), $invoice->personKey()]);
        $this->assertSame([1], array_values($this->provider->taken), 'The money moved once.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $third->id)->count(), 'The new payer is charged nothing for it.');
    }

    public function test_a_charge_sent_that_fails_leaves_the_invoice_owing_and_the_new_payers(): void
    {
        ['household' => $household, 'former' => $former, 'new' => $new, 'invoice' => $invoice] = $this->household();
        $this->savedFake($former, $this->plugin, 'neverWorks');
        $sent = $this->payments->charge($invoice);
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();

        $this->changePayer($household, $new);
        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $sent->refresh()->state);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([2500, $new->id], [$reader->view($invoice)->owed(), $invoice->personKey()]);
        $this->assertSame([2500, 0], [$reader->balance($new)->owed->amount, $reader->balance($former)->owed->amount]);
    }

    /**
     * A household on a membership, with an invoice of its membership raised for its payer.
     *
     * @param  bool  $withOther  Whether a third adult is added to it.
     * @return array{household: Household, former: Person, new: Person, other: ?Person, invoice: Invoice}
     */
    private function household(bool $withOther = false): array
    {
        $family = $this->fixture->family();
        $other = null;
        if ($withOther) {
            $other = $this->people->person(41);
            $this->assertTrue($this->app->make(HouseholdRepository::class)->add($family['household'], $other));
        }

        return ['household' => $family['household'], 'former' => $family['payer'], 'new' => $family['adult'], 'other' => $other, 'invoice' => $this->invoiceFor($family['household'])];
    }

    /**
     * An invoice of a household's membership, raised for its payer now.
     *
     * @param  Household  $household  The household.
     */
    private function invoiceFor(Household $household): Invoice
    {
        $payer = $this->stored(Person::class)->whereKey($household->refresh()->payer_person_id)->sole();
        $membership = $this->stored(Membership::class)->where('household_id', $household->id)->sole();

        return $this->ledgerRows->invoice($payer, [2500], InvoiceLineType::MembershipTerm, forId: $membership->public_id);
    }

    /**
     * Make another of the household's people its payer.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  The new payer.
     */
    private function changePayer(Household $household, Person $payer): void
    {
        $this->assertTrue($this->app->make(HouseholdRepository::class)->changePayer($household, $payer));
    }
}
