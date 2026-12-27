<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;

/**
 * What one instructor is owed and was paid, as the API gives it (INS-5, INS-6, INS-7):
 * what waits for the treasurer's approval, what is approved and on no payment, and what the payments of a
 * year come to, with the part of that which reimbursed supplies against a receipt (PAY-76, PAY-79), since that
 * part is not the instructor's income. Each is a list of one amount, in the organization's currency, or empty
 * for none: a money write in another currency is refused, and the currency is fixed once money is on file.
 */
final readonly class PersonInstructorPay
{
    /**
     * @param  list<Money>  $waiting  The lines that wait for approval, added up. Derived.
     * @param  list<Money>  $due  The approved lines on no payment that stands, added up: what is owed and not paid yet. Derived.
     * @param  list<Money>  $paidInYear  The lines of the payments that stand whose day paid falls in the year, added up. Derived.
     * @param  list<Money>  $reimbursedInYear  Of those, the `reimbursement` lines, added up: what was paid back and is not pay. Derived.
     */
    public function __construct(
        #[Derived] #[AtMost(1)] public array $waiting,
        #[Derived] #[AtMost(1)] public array $due,
        #[Derived] #[AtMost(1)] public array $paidInYear,
        #[Derived] #[AtMost(1)] public array $reimbursedInYear,
    ) {}
}
