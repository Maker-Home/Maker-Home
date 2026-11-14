<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Memberships\Money;

/**
 * A discount code to make (docs/design.md PAY-17): the code, its words, what it takes off and its limits.
 * Exactly one of the amount and the share is given.
 */
final readonly class NewDiscountCode
{
    /**
     * @param  string  $code  The code, as typed: it is kept in capitals.
     * @param  string  $words  What it is, as the line's adjustment says it.
     * @param  ?InvoiceLineKind  $lineKind  The kind of line it applies to; null for any kind but a donation.
     * @param  ?Money  $amountOff  What it takes off a line; null where it takes a share.
     * @param  ?int  $shareOffMillionths  The share it takes off, in millionths; null where it takes an amount.
     * @param  ?string  $forPersonId  The public id of the one person who may use it; null for anyone.
     * @param  ?int  $usesAllowed  How many uses it has in all; null for no limit.
     * @param  ?int  $usesPerPerson  How many uses one person has; null for no limit.
     * @param  ?string  $startsOn  The first day it may be used, `Y-m-d`; null from today.
     * @param  ?string  $endsOn  The last day it may be used, `Y-m-d`; null for no end.
     */
    public function __construct(
        public string $code,
        public string $words,
        public ?InvoiceLineKind $lineKind,
        public ?Money $amountOff,
        public ?int $shareOffMillionths,
        public ?string $forPersonId = null,
        public ?int $usesAllowed = null,
        public ?int $usesPerPerson = null,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
    ) {}
}
