<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsDropReason;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentMethods;
use App\Support\Billing\BillingDay;
use Illuminate\Support\Facades\DB;

/**
 * A renewal's charge dropped unsent because its method ended or a line owes less is ordered again once,
 * at once, for what still owes, on the payer's saved method now (docs/design.md PAY-8, PAY-16, PAY-22):
 * the payer who replaced the card pays once on the new one; after an admin recorded part, the second
 * charge is for the rest; a payer who removed the card has a case opened for each thing. A charge ordered
 * again is never ordered a third time. The order made again spends the payer's credit first (PAY-32): credit
 * that came in meanwhile pays part and the card the rest, or pays it all, and then nothing is charged and no
 * case opens.
 */
final class DroppedRenewalTest extends BillingTestCase
{
    public function test_a_renewal_waiting_on_the_company_is_charged_on_the_card_that_replaced_its_own_once(): void
    {
        [$payer, $invoice, $first] = $this->waitingRenewal();
        $replaced = $this->app->make(PaymentMethods::class)->replace($payer, $this->plugin, $this->fakeMethod());
        $this->assertInstanceOf(PaymentMethod::class, $replaced);

        $this->sendAgain();

        $charges = $this->charges($payer);
        $this->assertCount(2, $charges);
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::MethodEnded->value], [$charges[0]->state, $charges[0]->detail]);
        $this->assertSame([PaymentsChargeState::Succeeded, $replaced->id, 2500, $first->origin_key.':again'], [$charges[1]->state, $charges[1]->payment_method_id, $charges[1]->amount, $charges[1]->origin_key]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charges[1]->public_id)->count(), 'The lines are paid once.');
        $this->assertSame([], $this->cases->opened);
    }

    public function test_after_an_admin_records_part_the_second_charge_is_for_the_rest(): void
    {
        [$payer, $invoice] = $this->waitingRenewal();
        $this->ledgerRows->pay($invoice, 1000);

        $this->sendAgain();

        $charges = $this->charges($payer);
        $this->assertCount(2, $charges);
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::OwesLess->value], [$charges[0]->state, $charges[0]->detail]);
        $this->assertSame([PaymentsChargeState::Succeeded, 1500], [$charges[1]->state, $charges[1]->amount]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_a_payer_who_removed_the_card_has_a_case_for_each_thing_and_nothing_is_ordered_again(): void
    {
        [$payer] = $this->waitingRenewal();
        $method = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $method);
        $this->app->make(PaymentMethods::class)->remove($method);

        $this->sendAgain();

        $this->assertCount(1, $this->charges($payer), 'Nothing is ordered on no card.');
        $this->assertCount(1, $this->cases->opened);
        $opening = array_values($this->cases->opened)[0];
        $this->assertSame([$payer->public_id, RecoveryCause::NoSavedMethod, null], [$opening->payerPersonId, $opening->cause, $opening->failedChargeId]);
    }

    public function test_a_charge_ordered_again_and_dropped_again_is_not_ordered_a_third_time_and_opens_the_cases(): void
    {
        [$payer, $invoice] = $this->waitingRenewal();
        $this->app->make(PaymentMethods::class)->replace($payer, $this->plugin, $this->fakeMethod());
        $this->company->answersWrong['chargeSavedMethod'] = 'emptyRefusal';
        $this->sendAgain(keepRefusing: true);
        $this->assertCount(2, $this->charges($payer));
        $this->ledgerRows->pay($invoice, 100);

        $this->sendAgain();

        $charges = $this->charges($payer);
        $this->assertCount(2, $charges, 'A charge ordered again is not ordered a third time.');
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::OwesLess->value], [$charges[1]->state, $charges[1]->detail]);
        $this->assertCount(1, $this->cases->opened);
    }

    public function test_a_renewal_not_yet_sent_gives_way_to_the_payer_paying_it_themselves_and_is_not_ordered_again(): void
    {
        [$payer, $invoice, $renewal] = $this->waitingRenewal();
        unset($this->company->answersWrong['chargeSavedMethod']);
        [, $as] = $this->signedIn(person: $payer);

        $paid = $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/savedMethodCharges', null, [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(202);
        $this->assertNotSame($renewal->public_id, $paid->json('charge.id'), 'The payer\'s own payment goes ahead.');
        $this->travel(5)->minutes();
        $this->settle();
        $this->work();

        $charges = $this->charges($payer);
        $this->assertCount(2, $charges);
        $this->assertSame([PaymentsChargeState::Dropped, PaymentsDropReason::Replaced->value], [$charges[0]->state, $charges[0]->detail]);
        $this->assertSame([PaymentsChargeState::Succeeded, $paid->json('charge.id')], [$charges[1]->state, $charges[1]->public_id]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame([], $this->cases->opened);
    }

    public function test_credit_that_came_in_meanwhile_is_spent_first_and_the_card_charged_the_rest(): void
    {
        [$payer, $invoice, $first] = $this->waitingRenewal();
        $replaced = $this->app->make(PaymentMethods::class)->replace($payer, $this->plugin, $this->fakeMethod());
        $this->assertInstanceOf(PaymentMethod::class, $replaced);
        $this->given($payer, 1000);

        $this->sendAgain();

        $charges = $this->charges($payer);
        $this->assertCount(2, $charges);
        $this->assertSame([PaymentsChargeState::Succeeded, 1500, $first->origin_key.':again'], [$charges[1]->state, $charges[1]->amount, $charges[1]->origin_key]);
        $this->assertSame([0, 0], [$this->app->make(LedgerReader::class)->view($invoice)->owed(), $this->app->make(LedgerReader::class)->spendableTotal($payer)]);
        $this->assertSame([], $this->cases->opened);
    }

    public function test_credit_that_pays_the_whole_renewal_orders_nothing_again_and_opens_no_case(): void
    {
        [$payer, $invoice] = $this->waitingRenewal();
        $this->app->make(PaymentMethods::class)->replace($payer, $this->plugin, $this->fakeMethod());
        $this->given($payer, 3000);

        $this->sendAgain();

        $this->assertCount(1, $this->charges($payer), 'Nothing is charged again.');
        $this->assertSame([0, 500], [$this->app->make(LedgerReader::class)->view($invoice)->owed(), $this->app->make(LedgerReader::class)->spendableTotal($payer)]);
        $this->assertSame([], $this->cases->opened);
    }

    /**
     * Give a person credit to spend.
     *
     * @param  Person  $person  The person.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $person, int $amount): void
    {
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($person, $this->ledgerRows->money($amount), 'A sample credit.')));
    }

    /**
     * A member whose renewal was invoiced and charged on its due day while the payment company could not
     * take it, so its charge waits as ordered.
     *
     * @return array{0: Person, 1: Invoice, 2: Charge} The payer, the renewal and its charge.
     */
    private function waitingRenewal(): array
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $billingDay = new BillingDay($today);
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $this->onDay($billingDay->monthsAfter($today, 1));
        $this->company->answersWrong['chargeSavedMethod'] = 'emptyRefusal';
        $this->runHour();
        $charge = $this->charges($payer)[0];
        $this->assertSame(PaymentsChargeState::Ordered, $charge->state);

        return [$payer, $this->renewals($payer)[0], $charge];
    }

    /**
     * Let the company take charges again, unless asked not to, and work what was put back.
     *
     * @param  bool  $keepRefusing  Whether the company still cannot take a charge.
     */
    private function sendAgain(bool $keepRefusing = false): void
    {
        if (! $keepRefusing) {
            unset($this->company->answersWrong['chargeSavedMethod']);
        }
        $this->travel(5)->minutes();
        $this->settle();
        $this->work();
    }

    /**
     * The payer's charges, the oldest first.
     *
     * @param  Person  $payer  The payer.
     * @return list<Charge>
     */
    private function charges(Person $payer): array
    {
        return array_values($this->stored(Charge::class)->where('person_id', $payer->id)->orderBy('id')->get()->all());
    }
}
