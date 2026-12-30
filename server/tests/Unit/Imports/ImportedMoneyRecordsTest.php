<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Integrations\ImportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Support\Imports\ImportedInvoice;
use App\Support\Imports\ImportedPayment;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRowProblem;
use PHPUnit\Framework\TestCase;

/**
 * How the import reads a source's invoices and payments by its own field names, and what it refuses (MIG-2,
 * PAY-1, PAY-68).
 */
final class ImportedMoneyRecordsTest extends TestCase
{
    public function test_an_invoice_is_read_with_its_lines_and_taxes_and_the_defaults_where_the_source_says_nothing(): void
    {
        $invoice = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '31', [
            ImportFields::PERSON_REFERENCE => 9,
            ImportFields::RAISED_ON => self::day(-3),
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Term',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => '4000',
            ImportFields::lineField(0, ImportFields::LINE_TYPE) => 'membershipTerm',
            ImportFields::taxField(0, 0, ImportFields::TAX_NAME) => 'Tax',
            ImportFields::taxField(0, 0, ImportFields::TAX_RATE) => 50000,
            ImportFields::taxField(0, 0, ImportFields::TAX_AMOUNT) => 200,
            ImportFields::lineField(1, ImportFields::LINE_WORDS) => 'Back',
            ImportFields::lineField(1, ImportFields::LINE_AMOUNT) => '-1000',
            ImportFields::lineField(3, ImportFields::LINE_WORDS) => 'After a gap, never read',
        ]), 'XTS', 'key');

        $this->assertInstanceOf(ImportedInvoice::class, $invoice);
        $this->assertSame(['9', LedgerInvoiceType::ByHand, self::day(-3), self::day(-3), 'XTS', null], [$invoice->personReference, $invoice->type, $invoice->raisedOn, $invoice->dueOn, $invoice->currency, $invoice->paidAtSource]);
        $this->assertCount(2, $invoice->lines);
        $this->assertSame([InvoiceLineType::MembershipTerm, InvoiceLineType::Fee], [$invoice->lines[0]->item->type, $invoice->lines[1]->item->type]);
        $this->assertSame('key', $invoice->lines[0]->item->forId);
        $this->assertSame(3200, $invoice->total());
        $this->assertSame(3200, $invoice->owedAtSource());
    }

    public function test_an_invoice_that_cannot_be_one_says_why(): void
    {
        $line = [ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Fee', ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 100];
        $cases = [
            'This invoice does not name the person who pays it, so it is not brought.' => [ImportFields::RAISED_ON => self::day(-3), ...$line],
            'This invoice carries neither the day it was created nor the day it is due, so it is not brought.' => [ImportFields::PERSON_REFERENCE => 'p', ...$line],
            'This invoice has no line, so it is not brought.' => [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3)],
            'Line 1 of this invoice does not carry both its words and its amount, so the invoice is not brought.' => [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3), ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => '1.50'],
            'The taxes on line 1 of this invoice do not lie on the side of nothing its amount does, so the invoice is not brought.' => [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3), ...$line, ImportFields::taxField(0, 0, ImportFields::TAX_NAME) => 'Tax', ImportFields::taxField(0, 0, ImportFields::TAX_RATE) => 1, ImportFields::taxField(0, 0, ImportFields::TAX_AMOUNT) => -5],
            'This invoice\'s type is not a type of invoice here, so it is not brought. The field map may not read its type.' => [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3), ImportFields::INVOICE_TYPE => 'Donation', ...$line],
        ];
        foreach ($cases as $why => $fields) {
            $read = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '1', $fields), 'XTS', 'key');
            $this->assertInstanceOf(ImportRowProblem::class, $read, $why);
            $this->assertSame([$why, false], [$read->reason, $read->refused]);
        }
    }

    public function test_an_invoice_the_source_voided_is_read_without_a_line_and_one_that_stands_is_not(): void
    {
        $outline = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::RAISED_ON => self::day(-9), ImportFields::TOTAL => 4500, ImportFields::PAID_AMOUNT => 0];

        $voided = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '77', [...$outline, ImportFields::VOIDED_ON => self::day(-2)]), 'XTS', 'key');
        $standing = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '78', $outline), 'XTS', 'key');

        $this->assertInstanceOf(ImportedInvoice::class, $voided, 'A voided invoice is handled as voided, though its source gives it without its lines.');
        $this->assertSame([self::day(-2), []], [$voided->voidedOn, $voided->lines]);
        $this->assertInstanceOf(ImportRowProblem::class, $standing);
        $this->assertSame('This invoice has no line, so it is not brought.', $standing->reason, 'One that stands is never brought without its lines.');
    }

    public function test_the_sources_own_total_is_what_an_invoice_comes_to_for_the_comparison_and_an_outline_gives_it_alone(): void
    {
        $fields = [
            ImportFields::PERSON_REFERENCE => 'p',
            ImportFields::RAISED_ON => self::day(-3),
            ImportFields::TOTAL => 5375,
            ImportFields::PAID_AMOUNT => 5000,
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Term',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 5000,
        ];

        $this->assertSame([5375, 375], ImportedInvoice::figuresOf(new ImportedRecord(ImportType::Invoices, '5', $fields), 'XTS'));
        $this->assertSame([5000, 0], ImportedInvoice::figuresOf(new ImportedRecord(ImportType::Invoices, '5', array_diff_key($fields, [ImportFields::TOTAL => true])), 'XTS'), 'Its lines\' figure where the source gives none.');
        $this->assertSame([5375, 375], ImportedInvoice::outlineFiguresOf(new ImportedRecord(ImportType::Invoices, '5', [ImportFields::PERSON_REFERENCE => 'p', ImportFields::TOTAL => 5375, ImportFields::PAID_AMOUNT => 5000])));
        $this->assertNull(ImportedInvoice::outlineFiguresOf(new ImportedRecord(ImportType::Invoices, '5', [ImportFields::PERSON_REFERENCE => 'p'])), 'An outline with no total of its own adds to no total.');
        $this->assertNull(ImportedInvoice::outlineFiguresOf(new ImportedRecord(ImportType::Invoices, '5', [ImportFields::TOTAL => 100, ImportFields::VOIDED_ON => self::day(-1)])), 'Nor does a voided one.');
        $read = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '5', [...$fields, ImportFields::TOTAL => '5.00']), 'XTS', 'key');
        $this->assertInstanceOf(ImportRowProblem::class, $read);
        $this->assertSame('What this invoice says it comes to is not an amount, so it is not brought.', $read->reason);
    }

    public function test_what_a_payment_says_was_refunded_and_whether_it_is_a_donations_are_read_for_the_comparison(): void
    {
        $refunded = new ImportedRecord(ImportType::Payments, '41', [ImportFields::AMOUNT => 5000, ImportFields::REFUNDED_AMOUNT => 1500, ImportFields::PAYMENT_TYPE => ImportFields::DONATION]);
        $none = new ImportedRecord(ImportType::Payments, '42', [ImportFields::AMOUNT => 5000, ImportFields::REFUNDED_AMOUNT => 0]);

        $this->assertSame([1500, true], [ImportedPayment::refundedOf($refunded), ImportedPayment::isDonation($refunded)]);
        $this->assertSame([null, false], [ImportedPayment::refundedOf($none), ImportedPayment::isDonation($none)]);
    }

    public function test_a_payment_is_read_with_its_company_id_its_cards_last_digits_and_the_invoices_it_pays(): void
    {
        $payment = ImportedPayment::from(new ImportedRecord(ImportType::Payments, '40', [
            ImportFields::PERSON_REFERENCE => 'p',
            ImportFields::AMOUNT => 2500,
            ImportFields::RECEIVED_ON => self::day(-3),
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::PROVIDER_REFERENCE => 'ch_3MtwBwLkdIwHu7ix28a3tqPa',
            ImportFields::CARD_LAST_DIGITS => '0042',
            ImportFields::paysField(0) => 'a',
            ImportFields::paysField(1) => 'b',
            ImportFields::paysField(2) => 'a',
        ]), 'XTS');

        $this->assertInstanceOf(ImportedPayment::class, $payment);
        $this->assertSame([2500, LedgerPaymentMethod::Plugin, 'ch_3MtwBwLkdIwHu7ix28a3tqPa', '0042', ['a', 'b']], [$payment->amount, $payment->method, $payment->providerReference, $payment->cardLastDigits, $payment->invoiceReferences()]);
    }

    public function test_a_card_number_in_what_a_source_maps_to_the_payment_companys_id_is_refused_whole(): void
    {
        $base = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::AMOUNT => 2500, ImportFields::RECEIVED_ON => self::day(-3), ImportFields::PAYMENT_METHOD => 'plugin'];

        $read = ImportedPayment::from(new ImportedRecord(ImportType::Payments, '44', [...$base, ImportFields::PROVIDER_REFERENCE => '4111111111111111']), 'XTS');

        $this->assertInstanceOf(ImportRowProblem::class, $read, 'The id comes from another system\'s record, not from the company\'s own answer.');
        $this->assertEquals(ImportRowProblem::cardDetails('This payment'), $read);
    }

    public function test_a_card_number_typed_into_a_note_or_a_lines_words_is_found_however_it_is_run_on(): void
    {
        $payment = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::AMOUNT => 2500, ImportFields::RECEIVED_ON => self::day(-3), ImportFields::PAYMENT_METHOD => 'cash'];
        $invoice = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3), ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 1];
        foreach (['Card4111111111111111', 'Visa4111 1111 1111 1111', 'MC5555555555554444 exp 1227', '4111111111111111737'] as $typed) {
            $note = ImportedPayment::from(new ImportedRecord(ImportType::Payments, '45', [...$payment, ImportFields::NOTE => $typed]), 'XTS');
            $words = ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '46', [...$invoice, ImportFields::lineField(0, ImportFields::LINE_WORDS) => $typed]), 'XTS', 'k');

            $this->assertEquals(ImportRowProblem::cardDetails('This payment'), $note, "A note of {$typed}");
            $this->assertEquals(ImportRowProblem::cardDetails('This invoice'), $words, "A line's words of {$typed}");
        }
    }

    public function test_a_payment_holding_more_of_a_card_than_its_last_four_digits_is_refused_whole(): void
    {
        $base = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::AMOUNT => 2500, ImportFields::RECEIVED_ON => self::day(-3), ImportFields::PAYMENT_METHOD => 'cash'];
        foreach ([
            'a whole number in a note' => [ImportFields::NOTE => 'paid with 4111 1111 1111 1111'],
            'a whole number as the last digits' => [ImportFields::CARD_LAST_DIGITS => '4111111111111111'],
            'the last digits with a security code' => [ImportFields::CARD_LAST_DIGITS => '1111 737'],
            'more digits than the last four' => [ImportFields::CARD_LAST_DIGITS => '11111'],
        ] as $case => $more) {
            $read = ImportedPayment::from(new ImportedRecord(ImportType::Payments, '41', [...$base, ...$more]), 'XTS');
            $this->assertInstanceOf(ImportRowProblem::class, $read, $case);
            $this->assertTrue($read->refused, $case);
            $this->assertStringNotContainsString('1111', $read->reason, 'Its words hold nothing of the record.');
        }
        $this->assertInstanceOf(ImportRowProblem::class, ImportedInvoice::from(new ImportedRecord(ImportType::Invoices, '42', [ImportFields::PERSON_REFERENCE => 'p', ImportFields::DUE_ON => self::day(-3), ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Card 4111111111111111', ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 1]), 'XTS', 'k'));
    }

    public function test_a_payment_that_cannot_be_one_says_why(): void
    {
        $base = [ImportFields::PERSON_REFERENCE => 'p', ImportFields::AMOUNT => 2500, ImportFields::RECEIVED_ON => self::day(-3), ImportFields::PAYMENT_METHOD => 'cash'];
        foreach ([
            'This payment\'s amount is not greater than zero, so it is not brought.' => [ImportFields::AMOUNT => 0],
            'This payment does not carry the day it was received, so it is not brought.' => [ImportFields::RECEIVED_ON => null],
            'This payment gives no payment method known here, so it is not brought. The field map may not read its method.' => [ImportFields::PAYMENT_METHOD => 'Credit card'],
            'This payment\'s currency is not a currency\'s code, so it is not brought.' => [ImportFields::CURRENCY => 'dollars'],
        ] as $why => $more) {
            $read = ImportedPayment::from(new ImportedRecord(ImportType::Payments, '43', [...$base, ...$more]), 'XTS');
            $this->assertInstanceOf(ImportRowProblem::class, $read, $why);
            $this->assertSame([$why, false], [$read->reason, $read->refused]);
        }
    }

    public function test_an_amount_is_a_whole_count_of_minor_units(): void
    {
        $fields = ['a' => 12, 'b' => '-34', 'c' => '1.5', 'd' => 1.5, 'e' => '', 'f' => true];
        $this->assertSame([12, -34, false, false, null, false, null], [
            ImportFields::amount($fields, 'a'), ImportFields::amount($fields, 'b'), ImportFields::amount($fields, 'c'),
            ImportFields::amount($fields, 'd'), ImportFields::amount($fields, 'e'), ImportFields::amount($fields, 'f'), ImportFields::amount($fields, 'g'),
        ]);
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; negative goes back.
     */
    private static function day(int $days): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
