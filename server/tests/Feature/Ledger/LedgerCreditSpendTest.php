<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\NewPayment;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The one spender of credit and the one figure of it (docs/design.md PAY-32, PAY-41): the credit a payer may
 * spend, `spendableTotal`, is what `creditsToSpend` leaves; `spendCredit` spends it oldest first, up to a most
 * where one is given; a credit awaiting a decision is spent only once it is released, and then like any other;
 * and what of it comes off a charge is the least of it and the charge, read under the payer's lock inside the
 * charge's transaction. Payments, so each edge and each refusal has its test.
 */
final class LedgerCreditSpendTest extends LedgerTestCase
{
    public function test_credit_is_spent_oldest_first_and_no_more_than_the_most(): void
    {
        $payer = $this->people->person();
        $older = $this->given($payer, 300);
        $newer = $this->given($payer, 500);
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame(800, $reader->spendableTotal($payer));

        $this->assertSame(600, $this->ledger()->spendCredit($invoice, 600));

        $spent = $this->stored(PaymentAllocation::class)->whereIn('credit_id', [$older->id, $newer->id])->orderBy('id')->get()->map(static fn (PaymentAllocation $row): array => [$row->credit_id, $row->amount])->all();
        $this->assertSame([[$older->id, 300], [$newer->id, 300]], $spent, 'The oldest credit first, and no more than the most.');
        $this->assertSame([200, 1900], [$reader->spendableTotal($payer), $reader->view($invoice)->owed()]);
        $this->assertSame(200, $this->ledger()->spendCredit($invoice), 'With no most, what is left is spent.');
        $this->assertSame(0, $this->ledger()->spendCredit($invoice, 50), 'Nothing is left to spend.');
    }

    public function test_a_most_of_nothing_spends_nothing_and_one_below_nothing_is_refused(): void
    {
        $payer = $this->people->person();
        $this->given($payer, 300);
        $invoice = $this->ledgerRows->invoice($payer, [2500]);

        $this->assertSame(0, $this->ledger()->spendCredit($invoice, 0));
        $this->assertSame(300, $this->app->make(LedgerReader::class)->spendableTotal($payer));
        $this->expectException(\LogicException::class);
        $this->ledger()->spendCredit($invoice, -1);
    }

    public function test_a_credit_awaiting_a_decision_is_spent_only_once_it_is_released_and_then_as_any_credit(): void
    {
        $payer = $this->people->person();
        $payment = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money(700), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $payment);
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $reader = $this->app->make(LedgerReader::class);

        $this->assertSame([0, 0], [$reader->spendableTotal($payer), $reader->creditApplied($payer, 2500)], 'Awaiting, it comes off nothing.');
        $this->assertSame(0, $this->ledger()->spendCredit($invoice));

        $this->assertInstanceOf(CreditRelease::class, $this->ledger()->releaseCredit($payment, 'The payer may spend it.', ActedBy::person($this->people->person())));

        $this->assertSame([700, 700], [$reader->spendableTotal($payer), $reader->creditApplied($payer, 2500)]);
        $this->assertSame(700, $this->ledger()->spendCredit($invoice), 'Released, it is spent as any credit is.');
        $this->assertSame(1800, $reader->view($invoice)->owed());
    }

    public function test_what_comes_off_a_charge_is_the_least_of_the_credit_and_the_charge_read_in_its_transaction(): void
    {
        $payer = $this->people->person();
        $this->given($payer, 500);
        $reader = $this->app->make(LedgerReader::class);

        $this->assertSame([400, 500, 0, 0], [$reader->creditApplied($payer, 400), $reader->creditApplied($payer, 900), $reader->creditApplied($payer, 0), $reader->creditApplied($payer, -100)]);
        $this->assertSame([400, 500, 0], DB::transaction(fn (): array => [$this->ledger()->creditToApply($payer, 400), $this->ledger()->creditToApply($payer, 900), $this->ledger()->creditToApply($payer, 0)]));
        $this->expectException(\LogicException::class);
        $this->ledger()->creditToApply($payer, 400);
    }

    public function test_credit_to_apply_answers_a_payer_merged_away_as_not_found(): void
    {
        $payer = $this->people->person();
        $this->given($payer, 500);
        $kept = $this->people->person();
        DB::transaction(function () use ($payer, $kept): void {
            $merged = $this->stored(Person::class)->whereKey($payer->id)->sole();
            $merged->merged_into_person_id = $kept->id;
            $merged->save();
        });

        $answer = DB::transaction(fn (): int|Refusal => $this->ledger()->creditToApply($payer, 400));

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('notFound', $answer->code->value);
    }

    /**
     * Give a payer credit to spend.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units.
     */
    private function given(Person $payer, int $amount): Credit
    {
        $credit = $this->ledger()->giveCredit($payer, $this->ledgerRows->money($amount), 'A sample credit.');
        $this->assertInstanceOf(Credit::class, $credit);

        return $credit;
    }
}
