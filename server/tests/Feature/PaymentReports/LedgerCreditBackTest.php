<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\ActedBy;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The ledger gives back as credit what one source paid of a line (docs/design.md EVT-7, PAY-10, PAY-5):
 * a void of exactly the amount and a credit of it to who paid, naming the line and the source; what is
 * owed stays where it was. It gives no more than the source has left on the line: what was given back of
 * it before, by a credit or a refund, and what a refund of that payment on its way holds are taken off,
 * while a refund of another payment of the line on its way holds nothing back. Credit spent goes back to
 * whose credit it was. A line of another invoice and an amount of nothing are faults. Payments, so each
 * edge and refusal has its test.
 */
final class LedgerCreditBackTest extends PaymentReportsTestCase
{
    public function test_a_payment_s_part_goes_back_as_credit_to_its_payer_naming_the_payment_and_the_line(): void
    {
        [$invoice, $line, $payer] = $this->owing(2000);
        $cash = $this->cash($payer, 2000, $line);

        $void = $this->creditBack($invoice, $line, 1200, $cash);

        $this->assertInstanceOf(InvoiceAdjustment::class, $void);
        $this->assertSame([LedgerAdjustmentType::Void, 1200, null], [$void->type, $void->amount, $void->made_by_person_id]);
        $credit = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([$payer->id, 1200, $cash->id, null, false, 'Credit back.'], [$credit->payer_person_id, $credit->amount, $credit->from_payment_id, $credit->from_line_id, $credit->awaiting_decision, $credit->reason]);
        $figures = $this->app->make(LedgerReader::class)->figures([$line->id])[$line->id];
        $this->assertSame([0, 800, 800], [$figures->owed(), $figures->paid, $figures->charged()], 'Nothing more is owed, and what was paid is what is left.');
        $this->assertSame(1200, $this->app->make(LedgerReader::class)->balance($payer)->inCredit->amount);
    }

    public function test_no_more_than_the_source_has_left_on_the_line_is_given_back_and_a_refusal_writes_nothing(): void
    {
        [$invoice, $line, $payer] = $this->owing(2000);
        $cash = $this->cash($payer, 2000, $line);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $line, 1500, $cash));
        $before = [DB::table('credits')->count(), DB::table('invoice_adjustments')->count()];

        $refused = $this->creditBack($invoice, $line, 501, $cash);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::NothingOwed, ['amount' => 'At most 500.']], ApiTestCase::withoutTags([$refused->code, $refused->fields]));
        $this->assertSame($before, [DB::table('credits')->count(), DB::table('invoice_adjustments')->count()]);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $line, 500, $cash), 'The rest, exactly.');
        $this->assertInstanceOf(Refusal::class, $this->creditBack($invoice, $line, 1, $cash), 'Nothing is left.');
    }

    public function test_a_payment_that_paid_another_part_of_the_line_is_held_to_its_own_part(): void
    {
        [$invoice, $line, $payer] = $this->owing(2000);
        $first = $this->cash($payer, 1200, $line);
        $second = $this->cash($payer, 800, $line);

        $refused = $this->creditBack($invoice, $line, 801, $second);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NothingOwed, $refused->code);
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $line, 1200, $first));
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $line, 800, $second));
        $this->assertSame([$first->id => 1200, $second->id => 800], array_map(intval(...), $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->pluck('amount', 'from_payment_id')->all()));
    }

    public function test_credit_spent_goes_back_to_whose_credit_it_was(): void
    {
        [$invoice, $line, $payer] = $this->owing(2000);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($payer, new Money(2000, self::CURRENCY), 'A sample credit.')));
        $this->assertSame(2000, DB::transaction(fn (): int|Refusal => $this->app->make(Ledger::class)->spendCredit($invoice)));
        $spent = $this->stored(Credit::class)->where('payer_person_id', $payer->id)->sole();

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $line, 2000, $spent));

        $back = $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->sole();
        $this->assertSame([$payer->id, null, 2000], [$back->payer_person_id, $back->from_payment_id, $back->amount]);
        $this->assertInstanceOf(Refusal::class, $this->creditBack($invoice, $line, 1, $spent), 'What was given back is not given again.');
    }

    public function test_a_refund_of_another_payment_on_its_way_holds_nothing_back_and_one_of_this_payment_holds_its_part(): void
    {
        $paid = $this->paid([2000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($paid['invoice'])[0];
        $this->assertInstanceOf(InvoiceLine::class, $line);
        $this->confirmed($paid['payment'], 1500);

        $this->assertInstanceOf(Refusal::class, $this->creditBack($paid['invoice'], $line, 501, $paid['payment']), 'The order on its way holds its part.');
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($paid['invoice'], $line, 500, $paid['payment']), 'The rest of the payment\'s own part.');

        [$invoice, $shared, $payer] = $this->owing(2000);
        $cash = $this->cash($payer, 500, $shared);
        $this->payments->savedMethod($payer, $paid['plugin'], $this->fakeMethod());
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $card = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->confirmed($card, 1500);

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->creditBack($invoice, $shared, 500, $cash), 'Another payment\'s refund on its way holds nothing of the cash back.');
    }

    public function test_an_amount_of_nothing_and_a_line_of_another_invoice_are_faults(): void
    {
        [$invoice, $line, $payer] = $this->owing(2000);
        $cash = $this->cash($payer, 2000, $line);
        [$other] = $this->owing(1000);

        foreach ([[$invoice, 0], [$other, 100]] as [$on, $amount]) {
            try {
                $this->creditBack($on, $line, $amount, $cash);
                $this->fail('A fault is thrown.');
            } catch (\LogicException) {
                $this->assertSame(0, $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->count());
            }
        }
    }

    /**
     * An invoice of one line owing a price, with its payer.
     *
     * @param  int  $price  The line's price, in minor units.
     * @return array{0: Invoice, 1: InvoiceLine, 2: Person}
     */
    private function owing(int $price): array
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [$price]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $this->assertInstanceOf(InvoiceLine::class, $line);

        return [$invoice, $line, $payer];
    }

    /**
     * A payment in cash of part of a line, as an admin records it.
     *
     * @param  Person  $payer  Who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  InvoiceLine  $line  The line.
     */
    private function cash(Person $payer, int $amount, InvoiceLine $line): Payment
    {
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($payer, new Money($amount, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), [$line], recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);

        return $cash;
    }

    /**
     * Give back as credit, as the system.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  InvoiceLine  $line  The line.
     * @param  int  $amount  How much.
     * @param  Payment|Credit  $from  The source.
     */
    private function creditBack(Invoice $invoice, InvoiceLine $line, int $amount, Payment|Credit $from): InvoiceAdjustment|Refusal
    {
        return DB::transaction(fn (): InvoiceAdjustment|Refusal => $this->app->make(Ledger::class)->creditBack($invoice, $line, $amount, $from, 'Credit back.', ActedBy::system()));
    }
}
