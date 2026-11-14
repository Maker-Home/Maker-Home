<?php

declare(strict_types=1);

namespace Tests\Unit\Ledger;

use App\Contracts\Ledger\PaidLineHandler;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerLineState;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\LineFigures;
use App\Support\Ledger\RefundShares;
use App\Support\Memberships\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Ledger\RecordingPaidLineHandler;

/**
 * The ledger's arithmetic and values (docs/design.md PAY-5, PAY-69, SEC-59, decision 9 of the plan): what
 * a line owes and where it stands, a tax's share of a refund rounded half up, an amount in words, the
 * short reference, and one handler for a kind of paid line.
 */
final class LedgerValuesTest extends TestCase
{
    /**
     * A line's figures and what follows from them.
     *
     * @return array<string, array{0: LineFigures, 1: int, 2: LedgerLineState}>
     */
    public static function lines(): array
    {
        return [
            'nothing paid' => [new LineFigures(1070, 70, 0, 0, 0), 1070, LedgerLineState::Open],
            'part paid' => [new LineFigures(1070, 70, 0, 300, 0), 770, LedgerLineState::PartPaid],
            'paid, then refunded' => [new LineFigures(1070, 70, 0, 1070, 535), 0, LedgerLineState::Paid],
            'waived the rest' => [new LineFigures(1000, 0, 400, 600, 0), 0, LedgerLineState::Paid],
            'voided whole' => [new LineFigures(1000, 0, 1000, 0, 0), 0, LedgerLineState::Void],
            'gives back' => [new LineFigures(-200, 0, 0, 0, 0), 0, LedgerLineState::Credit],
        ];
    }

    #[DataProvider('lines')]
    public function test_a_line_owes_its_total_less_its_adjustments_and_what_was_paid(LineFigures $figures, int $owed, LedgerLineState $state): void
    {
        $this->assertSame($owed, $figures->owed());
        $this->assertSame($state, $figures->state());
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
        $this->assertSame($share, RefundShares::share($amount, $tax, $total));
    }

    public function test_a_share_of_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RefundShares::share(100, 10, 0);
    }

    public function test_an_amount_is_written_with_the_decimals_its_currency_has(): void
    {
        $this->assertSame('25.00 USD', LedgerAmounts::words(new Money(2500, 'USD')));
        $this->assertSame('1,234,567.05 USD', LedgerAmounts::words(new Money(123456705, 'USD')));
        $this->assertSame('-2.00 EUR', LedgerAmounts::words(new Money(-200, 'EUR')));
        $this->assertSame('2,500 JPY', LedgerAmounts::words(new Money(2500, 'JPY')));
        $this->assertSame('2.500 KWD', LedgerAmounts::words(new Money(2500, 'KWD')));
    }

    public function test_a_reference_is_the_first_characters_of_the_public_id(): void
    {
        $this->assertSame('Kq7mZx2N', LedgerReferences::of('Kq7mZx2NvR9tLb4WpY8sHd'));
    }

    public function test_a_kind_of_paid_line_has_one_handler_and_a_kind_without_one_has_none(): void
    {
        $handlers = new PaidLineHandlers;
        $handler = new RecordingPaidLineHandler;
        $handlers->register(InvoiceLineKind::MembershipTerm, static fn (): PaidLineHandler => $handler);

        $this->assertSame($handler, $handlers->of(InvoiceLineKind::MembershipTerm));
        $this->assertNull($handlers->of(InvoiceLineKind::Fee));
        $this->expectException(\LogicException::class);
        $handlers->register(InvoiceLineKind::MembershipTerm, static fn (): PaidLineHandler => new RecordingPaidLineHandler);
    }
}
