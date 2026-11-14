<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\Standing;

/**
 * Everything a membership's standing follows from, and the one function that derives it (docs/design.md
 * MEM-6, MEM-8, MEM-10, MEM-17, P6): its paid spans, its pauses, its plan's grace periods with the day
 * each began, the day it ends and the day it was canceled, if either. Nothing here is stored or cached;
 * the same function answers for any day, past, present or to come, from the facts as they stand.
 *
 * On a day, in this order: a suspended holder is suspended; past the day it ends, or canceled and past
 * its last paid day, it is ended; a pause that covers the day makes it paused; a span that covers the
 * day makes it good; with no span begun by then it is pending; within the grace after the last paid
 * day of the spans begun by then it is in grace; and otherwise lapsed. The grace is the one that held
 * on the day asked about, and it is counted in days no pause covers: it ends that many unpaused days
 * after the last paid day, so a pause that runs past the paid-through day leaves the grace whole for
 * the days after it resumes. Days are `Y-m-d` in the organization's time zone, and a span's last day
 * and a grace period's days are whole days.
 *
 * One more input is given beside the suspension: whether a standing condition holds the person at
 * pending (the plan's decision 44, {@see StandingConditions}). Held, a day that would stand good or in
 * grace is pending; every other answer stands as it is, so a suspension, an end, a pause and a lapse are
 * never hidden by it. A membership's own standing, which billing reads, is asked with nobody held.
 */
final readonly class MembershipFacts
{
    /**
     * @param  list<PaidSpan>  $spans  The paid spans, in any order.
     * @param  list<PauseSpan>  $pauses  The pauses, in any order.
     * @param  GracePeriods  $grace  The plan's grace periods, in whole days, each with the day it began.
     * @param  ?string  $endsOn  The last day it runs, where one is set.
     * @param  ?string  $canceledOn  The day it was canceled on, where it was.
     */
    public function __construct(
        public array $spans,
        public array $pauses,
        public GracePeriods $grace,
        public ?string $endsOn = null,
        public ?string $canceledOn = null,
    ) {}

    /**
     * The standing on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     * @param  bool  $heldPending  Whether a standing condition holds the person it is asked for at pending.
     */
    public function standingOn(string $day, bool $suspended, bool $heldPending = false): Standing
    {
        $standing = $this->unheldStandingOn($day, $suspended);

        return $heldPending && in_array($standing, [Standing::Good, Standing::Grace], true) ? Standing::Pending : $standing;
    }

    /**
     * The standing on a day with no condition holding anyone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     */
    private function unheldStandingOn(string $day, bool $suspended): Standing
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
        foreach ($this->spans as $span) {
            if ($span->covers($day)) {
                return Standing::Good;
            }
        }
        $lastPaid = $this->lastPaidBy($day);
        if ($lastPaid === null) {
            return Standing::Pending;
        }
        $graceEnds = $this->graceEndsAfter($lastPaid, $this->grace->on($day));

        return $graceEnds === null || $day <= $graceEnds ? Standing::Grace : Standing::Lapsed;
    }

    /**
     * The last paid day of the spans begun by a day; null while none has begun, and null for a span
     * without charge that has no end.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function lastPaidBy(string $day): ?string
    {
        $lastPaid = null;
        foreach ($this->spans as $span) {
            if ($span->startsOn <= $day && $span->paidThrough !== null) {
                $lastPaid = max($lastPaid ?? $span->paidThrough, $span->paidThrough);
            }
        }

        return $lastPaid;
    }

    /**
     * The pause that covers a day, if one does: the one that began last, where two overlap.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function pauseCovering(string $day): ?PauseSpan
    {
        $covering = null;
        foreach ($this->pauses as $pause) {
            if ($pause->covers($day) && ($covering === null || $pause->startsOn > $covering->startsOn)) {
                $covering = $pause;
            }
        }

        return $covering;
    }

    /**
     * The days on which the standing may differ from the day before, each once and in order: where a
     * span or a pause begins or ends, where a grace of any length that has held would end, where another
     * grace begins to apply, and where an end or a cancellation takes hold. On every other day the
     * standing is the day before's, so a change is found by asking these days alone.
     *
     * @return list<string>
     */
    public function boundaryDays(): array
    {
        $days = [];
        foreach ($this->spans as $span) {
            $days[] = $span->startsOn;
            if ($span->paidThrough !== null) {
                $days[] = self::addDays($span->paidThrough, 1);
                foreach ($this->grace->distinctDays() as $graceDays) {
                    $graceEnds = $this->graceEndsAfter($span->paidThrough, $graceDays);
                    if ($graceEnds !== null) {
                        $days[] = self::addDays($graceEnds, 1);
                    }
                }
            }
        }
        foreach ($this->pauses as $pause) {
            $days[] = $pause->startsOn;
            if ($pause->resumesOn !== null) {
                $days[] = $pause->resumesOn;
            }
        }
        $days = [...$days, ...$this->grace->changeDays()];
        if ($this->endsOn !== null) {
            $days[] = self::addDays($this->endsOn, 1);
        }
        if ($this->canceledOn !== null) {
            $days[] = self::addDays(max($this->paidThrough() ?? $this->canceledOn, $this->canceledOn), 1);
        }
        $days = array_values(array_unique($days));
        sort($days, SORT_STRING);

        return $days;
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
     * The last day paid for, across every span, and never past the day it ends where one is set (MEM-11):
     * a membership ended early is paid for no longer. Null while no span is recorded, and null for a
     * membership without charge with a span that has no end and no end of its own.
     */
    public function paidThrough(): ?string
    {
        if ($this->spans === []) {
            return null;
        }
        $last = null;
        foreach ($this->spans as $span) {
            if ($span->paidThrough === null) {
                return $this->endsOn;
            }
            $last = $last === null ? $span->paidThrough : max($last, $span->paidThrough);
        }

        return $this->endsOn === null ? $last : min($last, $this->endsOn);
    }

    /**
     * The last day of the grace after a last paid day, counted in days no pause covers; null where a
     * pause with no day to resume on begins before the grace is spent, so the grace never runs out.
     *
     * @param  string  $lastPaid  The last paid day, `Y-m-d`.
     * @param  int  $graceDays  The grace in whole days.
     */
    private function graceEndsAfter(string $lastPaid, int $graceDays): ?string
    {
        $ends = $lastPaid;
        $day = self::addDays($lastPaid, 1);
        for ($left = $graceDays; $left > 0;) {
            $pause = $this->pauseCovering($day);
            if ($pause !== null) {
                if ($pause->resumesOn === null) {
                    return null;
                }
                $day = $pause->resumesOn;

                continue;
            }
            $ends = $day;
            $left--;
            $day = self::addDays($day, 1);
        }

        return $ends;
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
