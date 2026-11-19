<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Models\Memberships\Membership;

/**
 * A row of an item's included units that covers a person on a day (docs/design.md SVC-11): the row with
 * what it is included with, the membership it covers them through for a plan's row, and the last day a
 * term given under it may run to: the last day the membership is paid through, the day before the role's
 * holding ends, or the last day the certification's holding is valid.
 */
final readonly class IncludedCover
{
    /**
     * @param  IncludedWith  $with  The row and what it is included with.
     * @param  ?Membership  $membership  The membership on the row's plan that covers the person; null for a
     *                                   role's or a certification's row, whose number is the holder's own.
     * @param  ?string  $lastDay  The last day a term given under the row may run to, `Y-m-d`; null where
     *                            nothing bounds it.
     */
    public function __construct(
        public IncludedWith $with,
        public ?Membership $membership,
        public ?string $lastDay,
    ) {}

    /**
     * The last day of a term given under the row: the earlier of the last day of the term it would pay
     * for and the last day the row covers the person to.
     *
     * @param  string  $termLastDay  The last day of the term it would pay for, `Y-m-d`.
     */
    public function endsOn(string $termLastDay): string
    {
        return $this->lastDay === null ? $termLastDay : min($termLastDay, $this->lastDay);
    }
}
