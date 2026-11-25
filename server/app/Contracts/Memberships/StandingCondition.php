<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Support\Memberships\CoverStart;
use App\Support\Memberships\StandingConditions;

/**
 * A condition that can hold a person at pending (docs/design.md MEM-6, the plan's decision 44): a part
 * registers one in {@see StandingConditions}, and standing asks every one of them. A membership that
 * would stand good or in grace for a person is pending for them while a condition holds them, and
 * nothing else of standing changes: a suspension, an end and a lapse stand as they are, and a
 * membership's own standing, which billing reads, never asks a condition.
 *
 * A condition is asked about each person with the day their cover began, so it can hold a membership
 * only for what was required on that day, and it answers as of the moment asked, past or now, from facts
 * whose times are kept. It reads, never writes, and answers for many people at many moments in a few
 * reads, since a page of a list, or a report over many moments, asks it once.
 */
interface StandingCondition
{
    /**
     * The covers the condition holds at pending at each of some moments, every moment answered in a
     * number of reads that does not grow with the moments.
     *
     * @param  list<array{covers: list<CoverStart>, at: \DateTimeImmutable}>  $asked  At each moment, each person with the day the cover asked about began.
     * @return list<list<CoverStart>> In the order asked: those of each moment's covers that it holds then, by their keys alone.
     */
    public function heldPendingAt(array $asked): array;
}
