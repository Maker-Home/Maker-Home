<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerLineState;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLinePriceChange;
use App\Models\Ledger\InvoiceLineTax;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Ledger\LineView;
use App\Support\PublicId;

/**
 * One line of an invoice, as the API gives it (PAY-5, PAY-42, PAY-68, PAY-70): what it is
 * for, its price before tax with how it was reached, each tax, the days it pays for, and what it comes to
 * now, worked out from the ledger's rows: its total, what voids and amounts waived took off it, what was paid of
 * it and given back, what is still owed and where it stands. A line below nothing gives back, and was
 * spent on the invoice's other lines as it was raised.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'membershipTerm', 'forId' => 'Bs5kD8tL', 'words' => 'Individual membership, one month', 'termStartsOn' => '2030-05-15', 'termEndsOn' => '2030-06-14', 'state' => 'paid'])]
final readonly class LedgerInvoiceLine
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  InvoiceLineType  $type  What type of line it is.
     * @param  string  $forId  The public id of what it is for: the membership, the holding, the donation, or the payer for a fee raised by hand.
     * @param  string  $words  What it says.
     * @param  Money  $amount  Its price before tax, after its price changes.
     * @param  list<LedgerPriceChange>  $priceChanges  How its price was reached, in the order the rules ran.
     * @param  list<LedgerLineTax>  $taxes  Its taxes.
     * @param  ?string  $termStartsOn  The first day it pays for; null for a line that pays for no days.
     * @param  ?string  $termEndsOn  The last day it pays for; null for a line that pays for no days, and for a membership's first term that waits for a program, whose days count from the day it starts (MEM-24).
     * @param  Money  $total  Its price and its taxes.
     * @param  Money  $adjusted  What voids and amounts waived took off it.
     * @param  list<LedgerAdjustment>  $adjustments  Its voids and amounts waived, the oldest first.
     * @param  Money  $paid  What was paid of it, by payments, credit and the invoice's lines that give back.
     * @param  Money  $refunded  What refunds gave back of it. A refund takes the same off what the line charges, so it leaves what is owed unchanged.
     * @param  Money  $owed  What is still owed on it.
     * @param  LedgerLineState  $state  Where it stands now.
     */
    public function __construct(
        public PublicId $id,
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $amount,
        public array $priceChanges,
        public array $taxes,
        #[Format(StringFormat::Date)] public ?string $termStartsOn,
        #[Format(StringFormat::Date)] public ?string $termEndsOn,
        public Money $total,
        public Money $adjusted,
        public array $adjustments,
        public Money $paid,
        public Money $refunded,
        public Money $owed,
        public LedgerLineState $state,
    ) {}

    /**
     * The answer for a line as read.
     *
     * @param  LineView  $view  The line with what it comes to.
     * @param  PublicId  $invoiceId  Its invoice's id.
     * @param  string  $currency  The invoice's currency.
     */
    public static function of(LineView $view, PublicId $invoiceId, string $currency): self
    {
        $line = $view->line;
        $figures = $view->figures;
        $money = static fn (int $amount): Money => new Money($amount, $currency);

        return new self(
            $line->publicId(),
            $line->type,
            $line->for_record,
            $line->words,
            $money($line->amount),
            array_map(static fn (InvoiceLinePriceChange $change): LedgerPriceChange => LedgerPriceChange::of($change, $currency), $view->priceChanges),
            array_map(static fn (InvoiceLineTax $tax): LedgerLineTax => LedgerLineTax::of($tax, $currency), $view->taxes),
            $line->term_starts_on,
            $line->term_ends_on,
            $money($figures->total),
            $money($figures->adjusted),
            array_map(static fn (InvoiceAdjustment $adjustment): LedgerAdjustment => LedgerAdjustment::of($adjustment, $invoiceId, $line->publicId(), $currency), $view->adjustments),
            $money($figures->paid),
            $money($figures->refunded),
            $money($figures->owed()),
            $figures->state(),
        );
    }
}
