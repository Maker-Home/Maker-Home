<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\NewPayment;

/**
 * Credit the treasurer releases is spent at once on what its payer already owes (docs/design.md PAY-41):
 * in the transaction of the release, the invoice due first first, until the amount released or what is
 * owed runs out. An invoice it pays in full sends its receipt, paid with credit; one it pays in part owes
 * the rest; and with nothing owed the credit stays to spend. Payments, so each edge has its test.
 */
final class LedgerReleasedCreditTest extends LedgerTestCase
{
    public function test_released_credit_pays_the_invoice_due_first_in_full_and_the_next_in_part(): void
    {
        $payer = $this->people->person();
        $later = $this->ledgerRows->invoice($payer, [2500], dueInDays: 5);
        $sooner = $this->ledgerRows->invoice($payer, [2500]);
        $payment = $this->awaiting($payer, 3000);

        $this->released($payment);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([0, 2000, 0], [$reader->view($sooner)->owed(), $reader->view($later)->owed(), $reader->spendableTotal($payer)], 'The invoice due first is paid first, and the rest comes off the next.');
        $this->assertContains(LedgerNotices::PAID_WITH_CREDIT, $this->noticesQueued($sooner->public_id), 'The invoice paid in full sends its receipt.');
        $this->assertNotContains(LedgerNotices::PAID_WITH_CREDIT, $this->noticesQueued($later->public_id), 'One paid in part sends none.');
    }

    public function test_released_credit_less_than_the_one_invoice_owed_pays_part_of_it(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1500, 1000]);
        $payment = $this->awaiting($payer, 700);

        $this->released($payment);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([1800, 0], [$reader->view($invoice)->owed(), $reader->spendableTotal($payer)]);
    }

    public function test_released_credit_with_nothing_owed_stays_to_spend(): void
    {
        $payer = $this->people->person();
        $paid = $this->ledgerRows->invoice($payer, [900]);
        $this->ledgerRows->pay($paid);
        $someoneElses = $this->ledgerRows->invoice($this->people->person(), [2500]);
        $payment = $this->awaiting($payer, 700);

        $this->released($payment);

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([700, 2500], [$reader->spendableTotal($payer), $reader->view($someoneElses)->owed()], 'Nothing of the payer\'s is owed, and another payer\'s invoice is not theirs to pay.');
    }

    public function test_a_second_release_spends_nothing_again(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [2500]);
        $payment = $this->awaiting($payer, 700);
        $this->released($payment);

        $this->assertNull($this->ledger()->releaseCredit($payment, 'Again.', ActedBy::person($this->people->person())));

        $this->assertSame(1800, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    /**
     * A payment of the payer's kept whole as credit awaiting a decision.
     *
     * @param  Person  $payer  The payer.
     * @param  int  $amount  How much, in minor units.
     */
    private function awaiting(Person $payer, int $amount): Payment
    {
        $payment = $this->ledger()->recordAwaitingDecision(new NewPayment($payer, $this->ledgerRows->money($amount), LedgerPaymentMethod::Cash, 'outside.'.$this->unknownId()->value, $this->ledgerRows->day(0), []), 'What it paid for could not be given.');
        $this->assertInstanceOf(Payment::class, $payment);

        return $payment;
    }

    /**
     * Release a payment's credit, as the treasurer does.
     *
     * @param  Payment  $payment  The payment.
     */
    private function released(Payment $payment): void
    {
        $this->assertInstanceOf(CreditRelease::class, $this->ledger()->releaseCredit($payment, 'The payer may spend it.', ActedBy::person($this->people->person())));
    }
}
