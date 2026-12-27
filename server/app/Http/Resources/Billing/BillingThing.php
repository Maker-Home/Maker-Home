<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Contracts\Billing\BilledThing;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * One thing billed to a payer (PAY-32): a membership, a service, a recurring donation, with
 * its present term, how it stands, the last day paid for, the day it next falls due and the day it is
 * next charged its price, and why its renewal is held, where it is.
 */
#[Example(['type' => 'membershipTerm', 'forId' => 'Bs5kD8tL', 'words' => 'Individual membership', 'termStartsOn' => '2030-05-15', 'termEndsOn' => '2030-06-14', 'state' => 'Active', 'paidThrough' => '2030-06-14', 'nextDueOn' => '2030-06-15', 'nextChargedOn' => '2030-06-15', 'renewsByInvoice' => false, 'renewalHoldReasons' => []])]
final readonly class BillingThing
{
    /**
     * @param  InvoiceLineType  $type  The type of line it is billed as.
     * @param  string  $forId  The public id of the thing.
     * @param  string  $words  What it is, for the payer: a membership by the plan it holds today, which a plan change set for a later day moves.
     * @param  ?string  $termStartsOn  The first day of its present term, the paid term that holds today or the last before it, `Y-m-d`; null where it is not billed by term or has none yet.
     * @param  ?string  $termEndsOn  The last day of its present term, `Y-m-d`; null where it is not billed by term or has none yet.
     * @param  string  $state  How it stands, in its part's words for the payer.
     * @param  ?string  $paidThrough  The last day paid for, `Y-m-d`; null where nothing is paid yet.
     * @param  ?string  $nextDueOn  The next day it falls due, `Y-m-d`; null where it falls due no more.
     * @param  ?string  $nextChargedOn  The next day it is charged its price, `Y-m-d`: the day it falls due, or later where free months cover the renewals before it; null where it is charged no more.
     * @param  bool  $renewsByInvoice  Whether it is invoiced on that day and paid by hand, never charged to the saved method.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why the billing schedule does not renew it by itself now, each reason that holds it; empty where nothing does.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        #[Derived] public string $words,
        #[Derived] public ?string $termStartsOn,
        #[Derived] public ?string $termEndsOn,
        #[Derived] public string $state,
        public ?string $paidThrough,
        public ?string $nextDueOn,
        public ?string $nextChargedOn,
        public bool $renewsByInvoice,
        /** @var list<RenewalHoldReason> Why the billing schedule does not renew it by itself now, each reason that holds it; empty where nothing does. */
        public array $renewalHoldReasons,
    ) {}

    /**
     * The answer for a thing as its part answered it.
     *
     * @param  BilledThing  $thing  The thing.
     * @param  bool  $renewsByInvoice  Whether it renews by invoice.
     * @param  list<RenewalHoldReason>  $renewalHoldReasons  Why its renewal is held now; empty where it is not.
     */
    public static function of(BilledThing $thing, bool $renewsByInvoice, array $renewalHoldReasons): self
    {
        return new self($thing->type, $thing->forId, $thing->description, $thing->term?->startsOn, $thing->term?->endsOn, $thing->state, $thing->paidThrough, $thing->nextDueDate, $thing->nextChargeDate, $renewsByInvoice, $renewalHoldReasons);
    }
}
