<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

/**
 * What each instructor is owed and not paid yet (INS-6), one item for each instructor and
 * currency, by the instructor's name. One page, whole.
 */
final readonly class PersonPaymentDueList
{
    /**
     * @param  list<PersonPaymentDue>  $items  What each is owed.
     */
    public function __construct(public array $items) {}
}
