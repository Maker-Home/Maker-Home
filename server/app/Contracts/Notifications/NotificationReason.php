<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * The check that a notification's reason still holds at the moment it is sent (docs/design.md NTF-4,
 * codingStandards Answers, failures and guards): a reminder about a renewal asks whether it is still
 * unpaid, so nobody is chased for something already done. Named by a {@see NotificationEntry}, made by
 * the container, and asked once for each channel just before it sends. It reads, and writes nothing.
 */
interface NotificationReason
{
    /**
     * Whether the notification should still go to this recipient.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient and the values.
     */
    public function isStillValid(NotificationEntry $entry, NotificationTarget $target): bool;
}
