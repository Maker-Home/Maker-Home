<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Notifications\NotificationReason;
use App\Services\Memberships\MembershipDays;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a message to clear a unit should still go (docs/design.md SVC-15, NTF-4): the holding it
 * names still stands expired or ended, its take not undone and its unit not found empty, so a renewal and a
 * confirmation that the unit is empty each silence every later message at once.
 */
final readonly class UnitStillToClear implements NotificationReason
{
    /**
     * @param  RecurringItemReader  $reader  The holding read whole.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private MembershipDays $days,
    ) {}

    /**
     * Whether the unit of the holding the message names is still to be cleared.
     *
     * @param  NotificationEntry  $entry  The notice.
     * @param  NotificationTarget  $target  The recipient, with the holding's id among the values.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $holdingId = $target->parameters['recurringItemId'] ?? null;
        $holding = is_string($holdingId) ? $this->reader->find($holdingId) : null;

        return $holding !== null && $this->reader->view($holding)->details->clearBy($this->days->today()) !== null;
    }
}
