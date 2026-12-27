<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Derived;

/**
 * What one instructor is owed and was paid, as the API gives it (INS-5, INS-6, INS-7):
 * what waits for the treasurer's approval, what is approved and on no payment, and what the payments of a
 * year come to, with the part of that which reimbursed supplies against a receipt (PAY-76, PAY-79), since that
 * part is not the instructor's income. Each is one amount in the organization's currency, or null where there
 * is no line to add up.
 */
final readonly class PersonInstructorPay
{
    /**
     * @param  Money|null  $waiting  The lines that wait for approval, added up, or null where none waits. Derived.
     * @param  Money|null  $due  The approved lines on no payment that stands, added up: what is owed and not paid yet, or null where none is. Derived.
     * @param  Money|null  $paidInYear  The lines of the payments that stand whose day paid falls in the year, added up, or null where none was paid. Derived.
     * @param  Money|null  $reimbursedInYear  Of those, the `reimbursement` lines, added up: what was paid back and is not pay, or null where none was. Derived.
     */
    public function __construct(
        #[Derived] public ?Money $waiting,
        #[Derived] public ?Money $due,
        #[Derived] public ?Money $paidInYear,
        #[Derived] public ?Money $reimbursedInYear,
    ) {}
}
