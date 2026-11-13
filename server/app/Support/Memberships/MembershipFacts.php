<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\Standing;

/**
 * Everything a membership's standing follows from, and the one function that derives it (docs/design.md
 * MEM-6, MEM-8, MEM-10, P6): its paid spans, its pauses, its plan's grace period in days, the day it
 * ends and the day it was canceled, if either. Nothing here is stored or cached; the same function
 * answers for any day, past, present or to come, from the facts as they stand.
 *
 * On a day, in this order: a suspended holder is suspended; past the day it ends, or canceled and past
 * its last paid day, it is ended; a pause that covers the day makes it paused; a span that covers the
 * day makes it good; with no span begun by then it is pending; within the grace days after the last
 * paid day of the spans begun by then it is in grace; and otherwise lapsed. Days are `Y-m-d` in the
 * organization's time zone, and a span's last day and a grace period's days are whole days.
 */
final readonly class MembershipFacts
{
    /**
     * @param  list<PaidSpan>  $spans  The paid spans, in any order.
     * @param  list<PauseSpan>  $pauses  The pauses, in any order.
     * @param  int  $graceDays  The plan's grace period, in whole days.
     * @param  ?string  $endsOn  The last day it runs, where one is set.
     * @param  ?string  $canceledOn  The day it was canceled on, where it was.
     */
    public function __construct(
        public array $spans,
        public array $pauses,
        public int $graceDays,
        public ?string $endsOn = null,
        public ?string $canceledOn = null,
    ) {}

    /**
     * The standing on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     */
    public function standingOn(string $day, bool $suspended): Standing
    {
        if ($suspended) {
            return Standing::Suspended;
        }
        if ($this->endsOn !== null && $day > $this->endsOn) {
            return Standing::Ended;
        }
        if ($this->canceledOn !== null && $day > max($this->paidThrough() ?? $this->canceledOn, $this->canceledOn)) {
            return Standing::Ended;
        }
        foreach ($this->pauses as $pause) {
            if ($pause->covers($day)) {
                return Standing::Paused;
            }
        }
        $lastPaid = null;
        $begun = false;
        foreach ($this->spans as $span) {
            if ($span->covers($day)) {
                return Standing::Good;
            }
            if ($span->startsOn <= $day) {
                $begun = true;
                $lastPaid = max($lastPaid ?? $span->paidThrough, $span->paidThrough);
            }
        }
        if (! $begun || $lastPaid === null) {
            return Standing::Pending;
        }

        return $day <= self::addDays($lastPaid, $this->graceDays) ? Standing::Grace : Standing::Lapsed;
    }

    /**
     * The day it started: the first day of its earliest span; null while none is recorded.
     */
    public function startedOn(): ?string
    {
        $first = null;
        foreach ($this->spans as $span) {
            $first = $first === null ? $span->startsOn : min($first, $span->startsOn);
        }

        return $first;
    }

    /**
     * The last day paid for, across every span; null while none is recorded, and null for a membership
     * without charge with a span that has no end.
     */
    public function paidThrough(): ?string
    {
        $last = null;
        foreach ($this->spans as $span) {
            if ($span->paidThrough === null) {
                return null;
            }
            $last = $last === null ? $span->paidThrough : max($last, $span->paidThrough);
        }

        return $last;
    }

    /**
     * A day some whole days after another; a negative count goes back.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days on.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public static function addDays(string $day, int $days): string
    {
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($moment === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $moment->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
