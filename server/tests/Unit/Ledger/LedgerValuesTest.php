<?php

declare(strict_types=1);

namespace Tests\Unit\Ledger;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerLineState;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\RefundShares;
use App\Support\Memberships\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * The ledger's arithmetic and values (docs/design.md PAY-5, PAY-69, SEC-59, decision 9 of the plan): what
 * a line owes and where it stands, a tax's share of a refund rounded half up, an amount in words, the
 * short reference, one handler for a type of paid line, and a payment that names each line once.
 */
final class LedgerValuesTest extends TestCase
{
    /**
     * A line's figures as the reader decided them, and the state they name.
     *
     * @return array<string, array{0: LineFigures, 1: LedgerLineState}>
     */
    public static function lines(): array
    {
        return [
            'nothing paid' => [new LineFigures(1070, 70, 0, 0, 0, 0, 1070, 1070, false, false), LedgerLineState::Open],
            'part paid' => [new LineFigures(1070, 70, 0, 0, 300, 0, 1070, 770, false, false), LedgerLineState::PartPaid],
            'waived in part, nothing paid' => [new LineFigures(1000, 0, 0, 400, 0, 0, 600, 600, false, false), LedgerLineState::Open],
            'paid, then refunded' => [new LineFigures(1070, 70, 0, 0, 1070, 535, 1070, 0, true, false), LedgerLineState::Paid],
            'waived the rest' => [new LineFigures(1000, 0, 0, 400, 600, 0, 600, 0, true, false), LedgerLineState::Paid],
            'waived whole' => [new LineFigures(1000, 0, 0, 1000, 0, 0, 0, 0, true, false), LedgerLineState::Paid],
            'priced at nothing' => [new LineFigures(0, 0, 0, 0, 0, 0, 0, 0, true, false), LedgerLineState::Paid],
            'voided whole' => [new LineFigures(1000, 0, 1000, 0, 0, 0, 0, 0, false, true), LedgerLineState::Void],
            'gives back' => [new LineFigures(-200, 0, 0, 0, 0, 0, 0, 0, false, false), LedgerLineState::Credit],
        ];
    }

    #[DataProvider('lines')]
    public function test_a_lines_state_is_named_from_what_the_reader_decided(LineFigures $figures, LedgerLineState $state): void
    {
        $this->assertSame($state, $figures->state());
        $this->assertSame($figures->voided + $figures->waived, $figures->adjusted);
    }

    public function test_what_a_line_still_stands_at_takes_off_its_voids_amounts_waived_refunds_and_what_later_lines_gave_back(): void
    {
        $this->assertSame(1070, (new LineFigures(1070, 70, 0, 0, 1070, 0, 1070, 0, true, false))->standing());
        $this->assertSame(1070 - 100 - 50 - 200 - 400, (new LineFigures(1070, 70, 100, 50, 920, 200, 920, 0, true, false, 400))->standing());
        $changed = new LineFigures(2500, 0, 0, 0, 2500, 0, 2500, 0, true, false, 1750);
        $this->assertSame([750, true, LedgerLineState::Paid], [$changed->standing(), $changed->paidInFull, $changed->state()], 'A later line that gives back part of it changes neither what is owed nor where it stands.');
        $this->assertSame(0, (new LineFigures(-200, 0, 0, 0, 0, 0, 0, 0, false, false))->standing(), 'A line that gives back stands at nothing.');
    }

    /**
     * A refund's amount, a tax, the line's total, and the tax's share.
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
     */
    public static function shares(): array
    {
        return [
            'whole' => [1070, 70, 1070, 70],
            'half' => [535, 70, 1070, 35],
            'rounds to the nearest' => [538, 60, 1075, 30],
            'rounds half up' => [50, 1, 100, 1],
            'just below a half' => [537, 15, 1075, 7],
            'nothing back' => [0, 70, 1070, 0],
            'an untaxed line' => [500, 0, 1000, 0],
        ];
    }

    #[DataProvider('shares')]
    public function test_a_tax_gives_back_its_share_of_a_refund_rounded_half_up(int $amount, int $tax, int $total, int $share): void
    {
        $this->assertSame($share, RefundShares::share(new Money($amount, 'USD'), $tax, $total)->amount);
    }

    public function test_a_share_of_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RefundShares::share(new Money(100, 'USD'), 10, 0);
    }

    public function test_an_amount_is_written_with_its_symbol_a_comma_between_thousands_and_the_decimals_its_currency_has(): void
    {
        $this->assertSame('$25.00', LedgerAmounts::words(new Money(2500, 'USD')));
        $this->assertSame('$15.00', LedgerAmounts::words(new Money(1500, 'USD')));
        $this->assertSame('$1,000.00', LedgerAmounts::words(new Money(100000, 'USD')));
        $this->assertSame('$1,234,567.05', LedgerAmounts::words(new Money(123456705, 'USD')));
        $this->assertSame('-€2.00', LedgerAmounts::words(new Money(-200, 'EUR')));
        $this->assertSame('CA$12.50', LedgerAmounts::words(new Money(1250, 'CAD')));
        $this->assertSame('1,000.00 CHF', LedgerAmounts::words(new Money(100000, 'CHF')), 'A currency with no symbol here has its code after the amount.');
        $this->assertSame('2,500 JPY', LedgerAmounts::words(new Money(2500, 'JPY')));
        $this->assertSame('2.500 KWD', LedgerAmounts::words(new Money(2500, 'KWD')));
    }

    public function test_a_reference_is_the_first_characters_of_the_public_id(): void
    {
        $this->assertSame('Kq7mZx2N', LedgerReferences::of('Kq7mZx2NvR9tLb4WpY8sHd'));
    }

    public function test_a_type_of_paid_line_has_one_handler_and_a_type_without_one_has_none(): void
    {
        $handlers = new PaidLineHandlers;
        $handler = new RecordingPaidLineHandler;
        $handlers->register(InvoiceLineType::MembershipTerm, static fn (): PaidLineHandler => $handler);

        $this->assertSame($handler, $handlers->of(InvoiceLineType::MembershipTerm));
        $this->assertNull($handlers->of(InvoiceLineType::Fee));
        $this->expectException(\LogicException::class);
        $handlers->register(InvoiceLineType::MembershipTerm, static fn (): PaidLineHandler => new RecordingPaidLineHandler);
    }

    public function test_a_payment_that_names_one_line_twice_is_refused(): void
    {
        $line = new InvoiceLine;
        $line->id = 41;
        $other = new InvoiceLine;
        $other->id = 42;
        $payer = new Person;
        new NewPayment($payer, new Money(2000, 'USD'), LedgerPaymentMethod::Plugin, 'charge.sampleReference', '2000-01-01', [$line, $other]);

        $this->expectException(\InvalidArgumentException::class);

        new NewPayment($payer, new Money(2000, 'USD'), LedgerPaymentMethod::Plugin, 'charge.sampleReference', '2000-01-01', [$line, $other, $line]);
    }
}
