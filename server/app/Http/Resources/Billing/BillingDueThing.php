<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Ledger\DueItem;

/**
 * One thing that falls due (PAY-33, PAY-13, MIG-27): what it is for, its words, its list
 * price and the days it pays for, whether a free month covers it, whether it renews by invoice, and why its
 * renewal is held, where it is.
 */
#[Example(['type' => 'membershipTerm', 'forId' => 'Bs5kD8tL', 'words' => 'Individual membership, one month', 'termStartsOn' => '2030-06-15', 'termEndsOn' => '2030-07-14', 'freeMonth' => false, 'renewsByInvoice' => false, 'renewalHoldReasons' => []])]
final readonly class BillingDueThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The public id of what it is for.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $listPrice  Its list price, before any discount or tax.
     * @param  ?string  $termStartsOn  The first day it pays for, `Y-m-d`; null for none.
     * @param  ?string  $termEndsOn  The last day it pays for, `Y-m-d`; null for none, and for a membership's first term that waits for a program, whose days count from the day it starts (MEM-24).
     * @param  bool  $freeMonth  Whether a free month covers it: it is invoiced at nothing, and is not in the renewal's total.
     * @param  bool  $renewsByInvoice  Whether it is invoiced on that day and paid by hand, never charged to the saved method.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why the billing schedule will not renew it by itself on that day, each reason that holds it; empty where nothing does. A held thing is not in the renewal's total.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $words,
        public Money $listPrice,
        public ?string $termStartsOn,
        public ?string $termEndsOn,
        public bool $freeMonth,
        public bool $renewsByInvoice,
        /** @var list<RenewalHoldReason> Why the billing schedule will not renew it by itself on that day, each reason that holds it; empty where nothing does. A held thing is not in the renewal's total. */
        public array $renewalHoldReasons,
    ) {}

    /**
     * The answer for a thing that falls due.
     *
     * @param  DueItem  $item  The thing.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why its renewal is held; empty where it is not.
     */
    public static function of(DueItem $item, bool $renewsByInvoice, array $renewalHoldReasons): self
    {
        return new self($item->type, $item->forId, $item->words, Money::of($item->amount), $item->term?->startsOn, $item->term?->endsOn, $item->freeMonthReason !== null, $renewsByInvoice, $renewalHoldReasons);
    }
}
