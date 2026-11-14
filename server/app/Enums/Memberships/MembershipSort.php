<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * The orders a list of memberships can be asked for in (docs/design.md API-5): by the last day paid for
 * or by the day it started, a leading minus from last to first. A membership with no such day yet, or
 * with no end, comes after every one that has one.
 */
enum MembershipSort: string
{
    /** By the last day paid for, first to last. */
    case PaidThrough = 'paidThrough';

    /** By the last day paid for, last to first. */
    case PaidThroughDescending = '-paidThrough';

    /** By the day it started, first to last. */
    case StartedOn = 'startedOn';

    /** By the day it started, last to first. */
    case StartedOnDescending = '-startedOn';

    /**
     * The derived column the list is ordered by.
     */
    public function column(): string
    {
        return match ($this) {
            self::PaidThrough, self::PaidThroughDescending => 'paid_through_order',
            self::StartedOn, self::StartedOnDescending => 'started_on_order',
        };
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return $this === self::PaidThroughDescending || $this === self::StartedOnDescending;
    }
}
