<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Http\Resources\Memberships\Money;
use App\Support\Ledger\DueItem;

/**
 * One thing that falls due (docs/design.md PAY-33, PAY-13, MIG-27): what it is for, its words, its list
 * price and the days it pays for, whether it renews by invoice, and why its renewal is held, where it is.
 */
final readonly class BillingDueThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it would be.
     * @param  string  $forId  The public id of what it is for.
     * @param  string  $words  What it says, for the payer.
     * @param  Money  $listPrice  Its list price, before any discount or tax.
     * @param  ?string  $termStartsOn  The first day it pays for, `Y-m-d`; null for none.
     * @param  ?string  $termEndsOn  The last day it pays for, `Y-m-d`; null for none.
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
        return new self($item->type, $item->forId, $item->words, Money::of($item->amount), $item->term?->startsOn, $item->term?->endsOn, $renewsByInvoice, $renewalHoldReasons);
    }
}
