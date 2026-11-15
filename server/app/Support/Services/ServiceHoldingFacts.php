<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Services\ServiceHoldingState;
use App\Support\Memberships\MembershipFacts;

/**
 * The facts a holding of an extra service stands on (docs/design.md SVC-4, SVC-5, SVC-8), and the one
 * rule that turns them into where it stands on a day, as standing is derived (P6): whether its take was
 * undone, whether ending it was asked for, whether its unit was found empty, its last paid day and its
 * service's grace in whole days.
 *
 * Its take undone, or its unit found empty, it has ended. Not yet paid for at all, its first charge not
 * yet settled, it is active, unless ending it was asked for. Paid through the day, it is active. Past its
 * last paid day it has ended where ending it was asked for, it is in grace for its service's grace, and it
 * has expired after that: its unit, where it has one, stays held until an admin finds it empty (SVC-8).
 * Pure: it reads no clock and keeps nothing.
 */
final readonly class ServiceHoldingFacts
{
    /**
     * @param  bool  $undone  Whether its take was undone.
     * @param  bool  $endingAsked  Whether ending it was asked for.
     * @param  bool  $released  Whether its unit was found empty.
     * @param  ?string  $paidThrough  Its last paid day, `Y-m-d`; null where nothing is paid yet.
     * @param  int  $graceDays  Its service's grace, in whole days.
     */
    public function __construct(
        public bool $undone,
        public bool $endingAsked,
        public bool $released,
        public ?string $paidThrough,
        public int $graceDays,
    ) {}

    /**
     * Where it stands on a day.
     *
     * @param  string  $day  The day, `Y-m-d` in the organization's time zone.
     */
    public function stateOn(string $day): ServiceHoldingState
    {
        if ($this->undone || $this->released) {
            return ServiceHoldingState::Ended;
        }
        if ($this->paidThrough === null || $day <= $this->paidThrough) {
            return $this->paidThrough === null && $this->endingAsked ? ServiceHoldingState::Ended : ServiceHoldingState::Active;
        }
        if ($this->endingAsked) {
            return ServiceHoldingState::Ended;
        }

        return $day <= MembershipFacts::addDays($this->paidThrough, $this->graceDays) ? ServiceHoldingState::Grace : ServiceHoldingState::Expired;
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

        return MembershipFacts::addDays($this->paidThrough, 1);
    }
}
