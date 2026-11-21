<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Derived;

/**
 * What one instructor is owed and was paid, as the API gives it (docs/design.md INS-5, INS-6, INS-7):
 * what waits for the treasurer's approval, what is approved and on no payment, and what the payments of a
 * year come to. Each is a list of amounts, one for each currency, empty for none.
 */
final readonly class PersonInstructorPay
{
    /**
     * @param  list<Money>  $waiting  The lines that wait for approval, added up for each currency. Derived.
     * @param  list<Money>  $due  The approved lines on no payment that stands, added up for each currency: what is owed and not paid yet. Derived.
     * @param  list<Money>  $paidInYear  The lines of the payments that stand whose day paid falls in the year, added up for each currency. Derived.
     */
    public function __construct(
        #[Derived] public array $waiting,
        #[Derived] public array $due,
        #[Derived] public array $paidInYear,
    ) {}
}
