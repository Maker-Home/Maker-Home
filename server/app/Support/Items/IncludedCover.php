<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Memberships\Membership;

/**
 * The row of an item's included units that covers a person on a day with room for one more unit
 * (docs/design.md SVC-11): the row with what it is included with, the membership it covers them through,
 * and the last day that membership is paid through, which a term given under it does not run past.
 */
final readonly class IncludedCover
{
    /**
     * @param  IncludedWith  $with  The row and what it is included with.
     * @param  Membership  $membership  The membership on the row's plan that covers the person.
     * @param  ?string  $paidThrough  The last day that membership is paid through, `Y-m-d`; null where none
     *                                is recorded, which bounds nothing.
     */
    public function __construct(
        public IncludedWith $with,
        public Membership $membership,
        public ?string $paidThrough,
    ) {}

    /**
     * The last day of a term given under the row: the earlier of the last day of the term it would pay
     * for and the last day the membership is paid through.
     *
     * @param  string  $termLastDay  The last day of the term it would pay for, `Y-m-d`.
     */
    public function endsOn(string $termLastDay): string
    {
        return $this->paidThrough === null ? $termLastDay : min($termLastDay, $this->paidThrough);
    }
}
