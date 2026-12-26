<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * What one instructor is owed in one currency and not paid yet, as the API gives it (INS-5,
 * INS-6): their approved lines on no payment that stands whose amount is not nothing, in full, and their
 * total. A payment is recorded for it only where the total is above nothing.
 */
#[Example(['payable' => true])]
final readonly class PersonPaymentDue
{
    /**
     * @param  Reference  $person  Whom it is owed to.
     * @param  Money  $amount  The total of the lines, with its sign. Derived.
     * @param  bool  $payable  Whether the total is above nothing, so a payment can be recorded for it. Derived.
     * @param  list<PersonEarning>  $earnings  The lines, the oldest first. Derived.
     */
    public function __construct(
        #[References('person')] public Reference $person,
        #[Derived] public Money $amount,
        #[Derived] public bool $payable,
        #[Derived] public array $earnings,
    ) {}
}
