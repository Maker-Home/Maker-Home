<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Contracts\Memberships\GraceExtensions;
use App\Enums\Memberships\MembershipStatus;

/**
 * Everything a membership's standing follows from, and the one function that derives it (docs/design.md
 * MEM-6, MEM-10, MEM-17, PAY-26, P6): its paid spans, its plan's grace periods with the day each began,
 * the admins' extensions of its grace with the day each was made, the day it ends and the day it was
 * canceled, if either. Nothing here is stored or cached; the same function answers for any day, past,
 * present or to come, from the facts as they stand.
 *
 * On a day, in this order: a suspended holder is suspended; past the day it ends, or canceled and past
 * its last paid day, it is ended; a span that covers the day makes it good; with no span begun by then it
 * is pending; within the grace after the last paid day of the spans begun by then it is in grace; and
 * otherwise lapsed. A paid first term that waits for a program covers no day, so a membership with nothing
 * else stands pending until that term starts (MEM-24), and the person is a member for sessions alone
 * ({@see firstTermWaitsOn()}). The grace is the one that held on the day asked about. Days are `Y-m-d` in the
 * organization's time zone, and a span's last day and a grace period's days are whole days.
 *
 * An extension is one more fact of that grace ({@see graceLastDay()}): the one in force on a day is the
 * newest made on or before it, and where it names a day, grace runs to the later of the plan's last day
 * of grace and that day. It belongs to the term that was unpaid when it was made: it holds only while the
 * last paid day is still before the day it was made, so once a payment reaches that day it gives nothing
 * more, and a later term's grace is the plan's own. Nothing records which term; it follows from the spans.
 * So an extension never shortens the plan's grace and runs out after its day; a clearing puts the plan's
 * grace back from the day it was made; and a day before an extension was made reads as it did, so no
 * past standing changes. A row applies from the moment it was made: standing asked at an earlier moment
 * of the same day reads the facts {@see asOf()} that moment, which leave it out.
 *
 * One more input is given beside the suspension: whether a standing condition holds the person at
 * pending (the plan's decision 44, {@see StatusConditions}). Held, a day that would stand good or in
 * grace is pending; every other answer stands as it is, so a suspension, an end and a lapse are never
 * hidden by it. A membership's own standing, which billing reads, is asked with nobody held.
 */
final readonly class MembershipDetails
{
    /**
     * @param  list<PaidSpan>  $spans  The paid spans, in any order.
     * @param  GracePeriods  $grace  The plan's grace periods, in whole days, each with the day it began.
     * @param  ?string  $endsOn  The last day it runs, where one is set.
     * @param  ?string  $canceledOn  The day it was canceled on, where it was.
     * @param  list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>  $extensions  The admins' extensions of its grace and their clearings, the oldest first: each row's key, the moment and the day it was made, and its last day of grace, null for a clearing ({@see GraceExtensions}).
     */
    public function __construct(
        public array $spans,
        public GracePeriods $grace,
        public ?string $endsOn = null,
        public ?string $canceledOn = null,
        public array $extensions = [],
    ) {}

    /**
     * The standing on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     * @param  bool  $heldPending  Whether a standing condition holds the person it is asked for at pending.
     */
    public function getStatusOn(string $day, bool $suspended, bool $heldPending = false): MembershipStatus
    {
        $standing = $this->getUnheldStatusOn($day, $suspended);

        return $heldPending && in_array($standing, [MembershipStatus::Good, MembershipStatus::Grace], true) ? MembershipStatus::Pending : $standing;
    }

    /**
     * Whether a membership stands pending on a day only because its paid first term waits for a program
     * (MEM-24): no condition holds the person, nothing else makes it good, in grace, lapsed or ended, and the
     * waiting term's first day has come. Such a person is a member for events and classes alone (EVT-1).
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     * @param  bool  $heldPending  Whether a standing condition holds the person it is asked for at pending.
     */
    public function firstTermWaitsOn(string $day, bool $suspended, bool $heldPending = false): bool
    {
        if ($heldPending || $this->getUnheldStatusOn($day, $suspended) !== MembershipStatus::Pending) {
            return false;
        }
        foreach ($this->spans as $span) {
            if ($span->waits && $span->startsOn <= $day) {
                return true;
            }
        }

        return false;
    }

    /**
     * The standing on a day with no condition holding anyone.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  bool  $suspended  Whether the holder is suspended at the moment asked about.
     */
    private function getUnheldStatusOn(string $day, bool $suspended): MembershipStatus
    {
        if ($suspended) {
            return MembershipStatus::Suspended;
        }
        if ($this->endsOn !== null && $day > $this->endsOn) {
            return MembershipStatus::Ended;
        }
        $canceledLastDay = $this->canceledLastDay();
        if ($canceledLastDay !== null && $day > $canceledLastDay) {
            return MembershipStatus::Ended;
        }
        foreach ($this->spans as $span) {
            if ($span->covers($day)) {
                return MembershipStatus::Good;
            }
        }
        $lastPaid = $this->lastPaidBy($day);
        if ($lastPaid === null) {
            return MembershipStatus::Pending;
        }

        return $day <= $this->graceLastDay($lastPaid, $day) ? MembershipStatus::Grace : MembershipStatus::Lapsed;
    }

    /**
     * The last day of the grace that follows a day, as it stands on another: the plan's grace that held on
     * that day counted from the first, or the day of the extension in force then where it is later.
     *
     * @param  string  $after  The day grace is counted from, `Y-m-d`: the last paid day.
     * @param  string  $day  The day it is asked on, `Y-m-d`.
     */
    public function graceLastDay(string $after, string $day): string
    {
        $planLast = self::addDays($after, $this->grace->on($day));
        $extended = $this->extendedUntilOn($day);

        return $extended !== null && $extended > $planLast ? $extended : $planLast;
    }

    /**
     * The last day of grace as it stands on a day, the extension in force then counted: null where the
     * membership is not past its last paid day on it, a span covering it or none begun by then.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function graceEndsOn(string $day): ?string
    {
        foreach ($this->spans as $span) {
            if ($span->covers($day)) {
                return null;
            }
        }
        $lastPaid = $this->lastPaidBy($day);

        return $lastPaid === null ? null : $this->graceLastDay($lastPaid, $day);
    }

    /**
     * The last day of grace the extension in force on a day names; null where none is in force, the newest
     * clears it, or the term it was made for has been paid.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private function extendedUntilOn(string $day): ?string
    {
        return $this->extensionOn($day)['until'] ?? null;
    }

    /**
     * The row of the extension that holds a day's grace: the newest row made on or before it, the later of
     * two made the same day, where it extends grace and the term it was made for is still unpaid, the last
     * paid day by then being before the day it was made. A membership with no paid day has no grace, so
     * none.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return ?array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}
     */
    private function extensionOn(string $day): ?array
    {
        $newest = null;
        foreach ($this->extensions as $extension) {
            if ($extension['from'] <= $day) {
                $newest = $extension;
            }
        }
        if ($newest === null || $newest['until'] === null) {
            return null;
        }
        $lastPaid = $this->lastPaidBy($day);

        return $lastPaid !== null && $lastPaid < $newest['from'] ? $newest : null;
    }

    /**
     * The key of the extension in force on a day, which an answer names: the one that holds the day's
     * grace, while its last day is that day or later. Null for none.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function extensionInForceOn(string $day): ?int
    {
        $extension = $this->extensionOn($day);

        return $extension === null || $extension['until'] === null || $extension['until'] < $day ? null : $extension['key'];
    }

    /**
     * The facts as they stood at a moment: the same, less any extension or clearing made after it, so a
     * look-back to an earlier moment of the day a row was made is answered without it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function asOf(\DateTimeImmutable $at): self
    {
        $made = array_values(array_filter($this->extensions, static fn (array $extension): bool => $extension['madeAt'] <= $at));

        return count($made) === count($this->extensions) ? $this : new self($this->spans, $this->grace, $this->endsOn, $this->canceledOn, $made);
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
     * The days on which the standing may differ from the day before, each once and in order: where a
     * span begins or ends, where a grace of any length that has held would end, where another
     * grace begins to apply, where an extension is made or cleared and the day after an extension's last,
     * and where an end or a cancellation takes hold. On every other day the standing is the day before's,
     * so a change is found by asking these days alone.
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
                    $days[] = self::addDays($span->paidThrough, $graceDays + 1);
                }
            }
        }
        $days = [...$days, ...$this->grace->changeDays()];
        foreach ($this->extensions as $extension) {
            $days[] = $extension['from'];
            if ($extension['until'] !== null) {
                $days[] = self::addDays($extension['until'], 1);
            }
        }
        if ($this->endsOn !== null) {
            $days[] = self::addDays($this->endsOn, 1);
        }
        $canceledLastDay = $this->canceledLastDay();
        if ($canceledLastDay !== null) {
            $days[] = self::addDays($canceledLastDay, 1);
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
     * a membership ended early is paid for no longer. Null while no span is recorded, null for a
     * membership without charge with a span that has no end and no end of its own, and a first term that
     * waits for a program pays for no day yet (MEM-24).
     */
    public function paidThrough(): ?string
    {
        $last = null;
        foreach ($this->spans as $span) {
            if ($span->waits) {
                continue;
            }
            if ($span->paidThrough === null) {
                return $this->endsOn;
            }
            $last = $last === null ? $span->paidThrough : max($last, $span->paidThrough);
        }

        return $this->endsOn === null || $last === null ? $last : min($last, $this->endsOn);
    }

    /**
     * The last day it runs (MEM-9, MEM-11): the day it ends where one is set, and for one canceled the later of
     * its last paid day and the day it was canceled, the earlier of the two where both hold. Null for a
     * membership with neither.
     */
    public function lastDay(): ?string
    {
        $canceled = $this->canceledLastDay();
        if ($this->endsOn === null || $canceled === null) {
            return $this->endsOn ?? $canceled;
        }

        return min($this->endsOn, $canceled);
    }

    /**
     * The last day a canceled membership runs: the later of its last paid day and the day it was canceled.
     * Null for one not canceled.
     */
    private function canceledLastDay(): ?string
    {
        return $this->canceledOn === null ? null : max($this->paidThrough() ?? $this->canceledOn, $this->canceledOn);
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
