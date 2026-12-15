<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Payments;

use App\ApiClient\LedgerInvoice;
use App\Enums\Tone;
use App\Support\Payments\InvoiceDocument;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * The invoice document's words and figures (docs/design.md PAY-13), one test for each state an invoice is in:
 * its stamp in its tone, the line under the balance due, and the totals, which end in the balance due or in
 * what is credited to the account.
 */
final class InvoiceDocumentTest extends TestCase
{
    /**
     * The document of an invoice as the ledger gives it.
     *
     * @param  array<string, mixed>  $fields  The invoice's fields over the sample's.
     */
    private static function document(array $fields): InvoiceDocument
    {
        return new InvoiceDocument(LedgerInvoice::fromArray(M::invoice('invoice', $fields)), new \DateTimeZone('America/New_York'));
    }

    /**
     * A payment of the invoice.
     *
     * @param  int  $cents  What it paid of it.
     * @param  string  $day  The day it was received.
     * @return array<string, mixed>
     */
    private static function payment(int $cents, string $day = M::DAY): array
    {
        return ['paymentId' => A::id('payment'), 'reference' => 'P-PAYMEN', 'method' => 'cash', 'receivedOn' => $day, 'amount' => M::money($cents)];
    }

    /**
     * The totals as the document lists them, each label by its amount.
     *
     * @return list<string>
     */
    private static function totals(InvoiceDocument $document): array
    {
        $rows = ['Subtotal '.$document->subtotal()];
        foreach ($document->taxes() as $tax) {
            $rows[] = $tax['label'].' '.$tax['amount'];
        }
        $rows[] = 'Total '.$document->total();
        foreach ($document->takenOff() as $taken) {
            $rows[] = $taken['label'].' '.$taken['amount'];
        }
        $rows[] = 'Paid '.$document->paid();
        if ($document->refunded() !== null) {
            $rows[] = 'Refunded '.$document->refunded();
        }
        $rows[] = implode(' ', $document->closing());

        return $rows;
    }

    public function test_an_unpaid_invoice_is_stamped_unpaid_and_due_on_its_day_with_each_tax_by_its_name_and_rate(): void
    {
        $tax = static fn (string $word, int $cents): array => ['id' => A::id($word), 'etag' => '"r12cfac1f7545610d3b46fe9899f155cd"', 'name' => 'State sales tax', 'rateMillionths' => 60000, 'amount' => M::money($cents)];
        $document = self::document(['etag' => '"r9b62bae9fa3af979c7954701007d3a64"', 'total' => M::money(3180), 'tax' => M::money(180), 'owed' => M::money(3180), 'lines' => [
            M::invoiceLine('line', 2000, ['taxes' => [$tax('tax', 120)], 'total' => M::money(2120), 'owed' => M::money(2120)]),
            M::invoiceLine('other', 1000, ['taxes' => [$tax('more', 60)], 'total' => M::money(1060), 'owed' => M::money(1060)]),
        ]]);

        $this->assertSame(['Unpaid', Tone::Neutral, '$31.80', 'Due 15 Jan 2030', null], [$document->stamp(), $document->stampTone(), $document->balanceDue(), $document->dueLine(), $document->dueTone()]);
        $this->assertSame(['Subtotal $30.00', 'State sales tax (6%) $1.80', 'Total $31.80', 'Paid $0.00', 'Balance due $31.80'], self::totals($document), 'A tax of the same name and rate is summed over the lines.');
    }

    public function test_an_overdue_invoice_is_stamped_overdue_and_says_since_when_in_the_danger_tone(): void
    {
        $document = self::document(['overdue' => true]);

        $this->assertSame(['Overdue', Tone::Danger, 'Overdue since 15 Jan 2030', Tone::Danger], [$document->stamp(), $document->stampTone(), $document->dueLine(), $document->dueTone()]);
        $this->assertSame(['Subtotal $15.00', 'Total $15.00', 'Paid $0.00', 'Balance due $15.00'], self::totals($document));
    }

    public function test_a_partly_paid_invoice_takes_off_what_was_paid_and_what_was_waived_and_says_what_is_paid_and_owed_of_each_line(): void
    {
        $document = self::document(['etag' => '"r4f9874b6732865bbd2225e8d1261a0f0"', 'state' => 'partPaid', 'paid' => M::money(1000), 'owed' => M::money(300), 'payments' => [self::payment(1000)], 'lines' => [
            M::invoiceLine('line', 1500, ['etag' => '"r87dfce2ceacce8ccedbbc239d5d627d6"', 'adjusted' => M::money(200), 'paid' => M::money(1000), 'owed' => M::money(300), 'state' => 'partPaid',
                'adjustments' => [['id' => A::id('adjust'), 'etag' => '"r076d36eaab9888adf59c4efd946edf82"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'type' => 'waive', 'amount' => M::money(200), 'reason' => 'Already cracked.', 'createdAt' => '2030-01-16T03:00:00Z']]]),
        ]]);

        $this->assertSame(['Partially paid', Tone::Warning, '$3.00', 'Due 15 Jan 2030'], [$document->stamp(), $document->stampTone(), $document->balanceDue(), $document->dueLine()]);
        $this->assertSame(['Subtotal $15.00', 'Total $15.00', "Waived \u{2212}$2.00", "Paid \u{2212}$10.00", 'Balance due $3.00'], self::totals($document));
        $this->assertSame(['Fee', 'Waived $2.00 on 15 Jan 2030: Already cracked.', '$10.00 paid, $3.00 owed'], $document->lines()[0]['details'], 'The day of a correction is the organization\'s.');
    }

    public function test_a_paid_invoice_is_paid_in_full_on_its_last_payments_day_and_a_refund_stands_beside_the_balance(): void
    {
        $document = self::document(['etag' => '"re7315c0526feb4722366b3fd15742752"', 'state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0), 'payments' => [self::payment(500, '2030-01-10'), self::payment(1000, '2030-01-12')],
            'lines' => [M::invoiceLine('line', 1500, ['etag' => '"r2210ea3df494dc8b81019eca3d7a522e"', 'paid' => M::money(1500), 'refunded' => M::money(400), 'owed' => M::money(0), 'state' => 'paid',
                'priceChanges' => [['amount' => M::money(-500), 'reason' => 'Member discount', 'rule' => 'Members']]])]]);

        $this->assertSame(['Paid', Tone::Success, '$0.00', 'Paid in full on 12 Jan 2030'], [$document->stamp(), $document->stampTone(), $document->balanceDue(), $document->dueLine()]);
        $this->assertSame(['Subtotal $15.00', 'Total $15.00', "Paid \u{2212}$15.00", 'Refunded $4.00', 'Balance due $0.00'], self::totals($document));
        $this->assertSame(['Fee', "List price $20.00, Member discount \u{2212}$5.00"], $document->lines()[0]['details']);
    }

    public function test_a_line_that_gives_back_is_a_credit_below_nothing_and_more_given_back_than_charged_is_credited_to_the_account(): void
    {
        $credit = M::invoiceLine('credit', -3871, ['etag' => '"r6c423efa6282733d8dcc0daf58720fb0"', 'type' => 'planChangeCredit', 'words' => 'Unused days of the old plan', 'total' => M::money(-3871), 'owed' => M::money(0), 'state' => 'credit']);
        $settled = self::document(['etag' => '"rac8ab36f7befbdc1174c61a5cfacb2ef"', 'type' => 'planChange', 'state' => 'paid', 'total' => M::money(2129), 'paid' => M::money(2129), 'owed' => M::money(0), 'payments' => [self::payment(2129)], 'lines' => [
            M::invoiceLine('line', 6000, ['etag' => '"re3e6d73abdf26f53f6dd12a8571d7092"', 'type' => 'planChangeCharge', 'paid' => M::money(6000), 'owed' => M::money(0), 'state' => 'paid']), $credit,
        ]]);
        $credited = self::document(['etag' => '"rac8ab36f7befbdc1174c61a5cfacb2ef"', 'type' => 'planChange', 'state' => 'paid', 'total' => M::money(-1871), 'paid' => M::money(0), 'owed' => M::money(0), 'lines' => [
            M::invoiceLine('line', 2000, ['etag' => '"re3e6d73abdf26f53f6dd12a8571d7092"', 'type' => 'planChangeCharge', 'paid' => M::money(2000), 'owed' => M::money(0), 'state' => 'paid']), $credit,
        ]]);

        $this->assertSame(["\u{2212}$38.71", ['Credit']], [$settled->lines()[1]['amount'], $settled->lines()[1]['details']]);
        $this->assertSame(['Subtotal $21.29', 'Total $21.29', "Paid \u{2212}$21.29", 'Balance due $0.00'], self::totals($settled), 'What the line gave back is taken off once, as a line.');
        $this->assertSame(['Subtotal −$18.71', 'Total −$18.71', 'Paid $0.00', 'Credited to your account $18.71'], self::totals($credited));
        $this->assertSame('Nothing due', $credited->dueLine(), 'Nothing was paid, so no day of paying.');
    }

    public function test_a_void_invoice_is_stamped_void_and_says_the_day_it_was_voided_with_its_lines_kept(): void
    {
        $document = self::document(['etag' => '"r21321184bdfbb365a63c1232134b40b2"', 'state' => 'void', 'overdue' => false, 'owed' => M::money(0), 'lines' => [
            M::invoiceLine('line', 1500, ['etag' => '"r021678071607b0f5187fc625e9d2d978"', 'adjusted' => M::money(1500), 'owed' => M::money(0), 'state' => 'void',
                'adjustments' => [['id' => A::id('adjust'), 'etag' => '"r076d36eaab9888adf59c4efd946edf82"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'type' => 'void', 'amount' => M::money(1500), 'reason' => 'Raised twice.', 'createdAt' => '2030-01-20T15:00:00Z']]]),
        ]]);

        $this->assertSame(['Void', Tone::Neutral, '$0.00', 'Voided on 20 Jan 2030', null], [$document->stamp(), $document->stampTone(), $document->balanceDue(), $document->dueLine(), $document->dueTone()]);
        $this->assertSame(['Subtotal $15.00', 'Total $15.00', "Voided \u{2212}$15.00", 'Paid $0.00', 'Balance due $0.00'], self::totals($document));
        $this->assertSame('$15.00', $document->lines()[0]['amount'], 'The line stays as it was charged.');
    }

    public function test_a_void_plan_change_invoice_takes_off_its_own_total_since_the_void_of_its_credit_line_puts_that_line_back(): void
    {
        $void = static fn (string $word, int $cents): array => [['id' => A::id($word), 'etag' => '"r076d36eaab9888adf59c4efd946edf82"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id($word.'Line'), 'type' => 'void', 'amount' => M::money($cents), 'reason' => 'The change was canceled.', 'createdAt' => '2030-01-20T15:00:00Z']];
        $document = self::document(['etag' => '"rac8ab36f7befbdc1174c61a5cfacb2ef"', 'type' => 'planChange', 'state' => 'void', 'total' => M::money(2129), 'owed' => M::money(0), 'lines' => [
            M::invoiceLine('line', 6000, ['etag' => '"re3e6d73abdf26f53f6dd12a8571d7092"', 'type' => 'planChangeCharge', 'adjusted' => M::money(6000), 'owed' => M::money(0), 'state' => 'void', 'adjustments' => $void('charge', 6000)]),
            M::invoiceLine('credit', -3871, ['etag' => '"r6c423efa6282733d8dcc0daf58720fb0"', 'type' => 'planChangeCredit', 'total' => M::money(-3871), 'adjusted' => M::money(3871), 'owed' => M::money(0), 'state' => 'void', 'adjustments' => $void('credit', 3871)]),
        ]]);

        $this->assertSame(['Subtotal $21.29', 'Total $21.29', "Voided \u{2212}$21.29", 'Paid $0.00', 'Balance due $0.00'], self::totals($document));
    }

    public function test_account_credit_spent_stands_as_a_row_of_the_payments_received_so_they_add_up_to_paid(): void
    {
        $spent = self::document(['etag' => '"re7315c0526feb4722366b3fd15742752"', 'state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0), 'payments' => [self::payment(1000)]]);
        $paidByPayments = self::document(['etag' => '"re7315c0526feb4722366b3fd15742752"', 'state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0), 'payments' => [self::payment(1500)]]);

        $this->assertSame(["\u{2212}$15.00", '$5.00'], [$spent->paid(), $spent->creditApplied()]);
        $this->assertNull($paidByPayments->creditApplied());
    }

    public function test_a_lines_period_is_its_two_days_and_a_first_term_that_waits_for_a_program_reads_from_its_first_day(): void
    {
        $document = self::document(['lines' => [
            M::invoiceLine('term', 2500, ['type' => 'membershipTerm', 'termStartsOn' => '2027-01-05', 'termEndsOn' => '2027-02-04']),
            M::invoiceLine('waiting', 2500, ['type' => 'membershipTerm', 'termStartsOn' => '2027-01-05', 'termEndsOn' => null]),
            M::invoiceLine('fee', 500),
        ]]);

        $this->assertSame(['5 Jan 2027 to 4 Feb 2027', 'From 5 Jan 2027', null], array_column($document->lines(), 'period'));
    }
}
