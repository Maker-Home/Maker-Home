<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\NotificationReason;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * A reason check a test answers (docs/design.md NTF-4): it holds until the test says it does not, and
 * counts how often it was asked.
 */
final class ScriptedReason implements NotificationReason
{
    /** Whether the reason still holds. */
    public bool $holds = true;

    /** How often it was asked. */
    public int $asked = 0;

    /**
     * Whether it still holds, as the test says.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     */
    #[\Override]
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool
    {
        $this->asked++;

        return $this->holds;
    }
}
