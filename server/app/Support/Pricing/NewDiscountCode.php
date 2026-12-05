<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * A discount code to make (docs/design.md PAY-17): the code, its words, what it takes off and its limits.
 * Exactly one of the amount and the share is given. It may be limited to an affiliation type
 * (MEM-23), and then may apply by itself, with no code typed.
 */
final readonly class NewDiscountCode
{
    /**
     * @param  string  $code  The code, as typed: it is kept in capitals.
     * @param  string  $words  What it is, as the line's adjustment says it.
     * @param  ?InvoiceLineType  $lineType  The type of line it applies to; null for any type but a donation.
     * @param  ?Money  $amountOff  What it takes off a line; null where it takes a share.
     * @param  ?int  $shareOffMillionths  The share it takes off, in millionths; null where it takes an amount.
     * @param  ?Person  $forPerson  The one person who may use it, as the step that resolves input ids found them; null for anyone.
     * @param  ?int  $usesAllowed  How many uses it has in all; null for no limit.
     * @param  ?int  $usesPerPerson  How many uses one person has; null for no limit.
     * @param  ?string  $startsOn  The first day it may be used, `Y-m-d`; null from today.
     * @param  ?string  $endsOn  The last day it may be used, `Y-m-d`; null for no end.
     * @param  ?AffiliationType  $affiliationType  The affiliation type it is limited to, as the step that resolves input ids found it; null for anyone.
     * @param  bool  $appliesByItself  Whether it applies to people with that affiliation with no code typed.
     */
    public function __construct(
        public string $code,
        public string $words,
        public ?InvoiceLineType $lineType,
        public ?Money $amountOff,
        public ?int $shareOffMillionths,
        public ?Person $forPerson = null,
        public ?int $usesAllowed = null,
        public ?int $usesPerPerson = null,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
        public ?AffiliationType $affiliationType = null,
        public bool $appliesByItself = false,
    ) {}
}
