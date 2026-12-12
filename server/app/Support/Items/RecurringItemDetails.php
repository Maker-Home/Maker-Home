<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\RecurringItemState;
use App\Support\Memberships\MembershipDetails;

/**
 * The facts a holding of an extra item stands on (docs/design.md SVC-4, SVC-5, SVC-8), and the one
 * rule that turns them into where it stands on a day, as standing is derived (P6): whether its take was
 * undone, whether ending it was asked for, whether its unit was found empty, its last paid day and its
 * item's grace in whole days, whether it is a donation, and the row of included units its latest span was
 * given under, where it was (SVC-11).
 *
 * Its take undone, or its unit found empty, it has ended. Not yet paid for at all, its first charge not
 * yet settled, it is active, unless ending it was asked for. Paid through the day, it is active. Past its
 * last paid day it has ended where ending it was asked for, it is in grace for its item's grace, and it
 * has expired after that: its unit, where it has one, stays held until an admin finds it empty (SVC-8).
 * A donation stopped has ended at once, whatever it was paid through (PAY-18). In grace or expired, with
 * no line of it still open, it may be renewed, unless it is a donation.
 *
 * From the first day it stands expired or ended, but for a take undone or a unit found empty, its unit is
 * to be cleared by its item's days to clear after that day (SVC-15): the day after its grace ends; where ending
 * it was asked, the day after its last paid day, or the day ending was asked where that is later; or the day
 * ending it was asked where nothing was paid.
 * Pure: it reads no clock and keeps nothing.
 */
final readonly class RecurringItemDetails
{
    /**
     * @param  bool  $undone  Whether its take was undone.
     * @param  bool  $endingAsked  Whether ending it was asked for.
     * @param  bool  $released  Whether its unit was found empty.
     * @param  ?string  $paidThrough  Its last paid day, `Y-m-d`; null where nothing is paid yet.
     * @param  int  $graceDays  Its item's grace, in whole days.
     * @param  bool  $donation  Whether it is a donation, which ends at once when it is stopped.
     * @param  ?int  $includedUnitKey  The row key of the included units its latest span was given under;
     *                                 null where that span was paid, given without charge or brought.
     * @param  int  $clearDays  Its item's days to clear a unit once it ends or expires (SVC-15).
     * @param  ?string  $endingAskedOn  The day ending it was asked, `Y-m-d` in the organization's time zone;
     *                                  null where it was not.
     */
    public function __construct(
        public bool $undone,
        public bool $endingAsked,
        public bool $released,
        public ?string $paidThrough,
        public int $graceDays,
        public bool $donation = false,
        public ?int $includedUnitKey = null,
        public int $clearDays = 0,
        public ?string $endingAskedOn = null,
    ) {}

    /**
     * Where it stands on a day.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     */
    public function stateOn(string $day): RecurringItemState
    {
        if ($this->undone || $this->released || ($this->donation && $this->endingAsked)) {
            return RecurringItemState::Ended;
        }
        if ($this->paidThrough === null || $day <= $this->paidThrough) {
            return $this->paidThrough === null && $this->endingAsked ? RecurringItemState::Ended : RecurringItemState::Active;
        }
        if ($this->endingAsked) {
            return RecurringItemState::Ended;
        }

        return $day <= MembershipDetails::addDays($this->paidThrough, $this->graceDays) ? RecurringItemState::Grace : RecurringItemState::Expired;
    }

    /**
     * Whether it may be renewed on a day: it is not a donation, which is not renewed; it is in grace or
     * expired, so it was not undone, not asked to end and its unit not found empty; and no line of it is
     * still open.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     * @param  bool  $lineOpen  Whether a line of it is still open.
     */
    public function renewableOn(string $day, bool $lineOpen): bool
    {
        return ! $this->donation && ! $lineOpen && in_array($this->stateOn($day), [RecurringItemState::Grace, RecurringItemState::Expired], true);
    }

    /**
     * The last day before it expires: its last paid day and its item's grace; null where nothing is paid
     * yet.
     */
    public function graceEndsOn(): ?string
    {
        return $this->paidThrough === null ? null : MembershipDetails::addDays($this->paidThrough, $this->graceDays);
    }

    /**
     * The next day it falls due, the day after its last paid day; null where it renews no more, or nothing
     * is paid yet.
     */
    public function nextDueOn(): ?string
    {
        if ($this->undone || $this->released || $this->endingAsked || $this->paidThrough === null) {
            return null;
        }

        return MembershipDetails::addDays($this->paidThrough, 1);
    }

    /**
     * The first day it stands expired or ended, where it does so on a day and its unit is still to be
     * cleared: the day after its grace ends; where ending it was asked, the day after its last paid day, or the
     * day ending was asked where that is later, as when it was asked in grace; or the day ending it was asked
     * where nothing was paid (SVC-15). Null while it runs, and once its take was
     * undone or its unit found empty.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     */
    public function endedOn(string $day): ?string
    {
        if ($this->undone || $this->released || ! in_array($this->stateOn($day), [RecurringItemState::Expired, RecurringItemState::Ended], true)) {
            return null;
        }
        if ($this->paidThrough === null || ($this->donation && $this->endingAsked)) {
            return $this->endingAskedOn ?? $day;
        }

        if (! $this->endingAsked) {
            return MembershipDetails::addDays($this->paidThrough, $this->graceDays + 1);
        }
        // Asked in grace, it stands ended only from the day it was asked.
        $afterPaid = MembershipDetails::addDays($this->paidThrough, 1);

        return $this->endingAskedOn !== null && $this->endingAskedOn > $afterPaid ? $this->endingAskedOn : $afterPaid;
    }

    /**
     * The day its unit is to be cleared by: its item's days to clear after the first day it stands expired
     * or ended (SVC-15). Null where {@see endedOn()} is.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     */
    public function clearBy(string $day): ?string
    {
        $ended = $this->endedOn($day);

        return $ended === null ? null : MembershipDetails::addDays($ended, $this->clearDays);
    }
}
