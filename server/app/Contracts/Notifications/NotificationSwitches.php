<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notifications\NotificationGroup;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Whether each notification is on for the whole organization (docs/design.md NTF-1, MIG-42): the one place the
 * notifier asks before it sends, and the one place a switch is turned. A notification is off until an admin
 * turns it on, so nothing is sent while the system the move leaves still carries that part of the business.
 * One that is always enabled ({@see NotificationEntry::$alwaysEnabled}) has no switch and is always on. A group
 * is a shortcut that turns every notification in it with a switch.
 */
interface NotificationSwitches
{
    /**
     * Whether the notification is sent: always for one that is always enabled, otherwise its switch.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    public function isEnabled(NotificationEntry $entry): bool;

    /**
     * Whether each notification is sent, as {@see isEnabled()} answers it, read at once for a list.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, bool> By each notification's key.
     */
    public function enabledOfEach(array $entries): array;

    /**
     * Turn a notification on or off for the organization.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  bool  $enabled  Whether it is to be sent.
     * @return true|Refusal A refusal with code `invalidArgument` for one that is always enabled; `unavailable`
     *                      while another change of it is still being saved.
     */
    public function set(NotificationEntry $entry, bool $enabled): true|Refusal;

    /**
     * Turn every notification of a group that has a switch on or off for the organization.
     *
     * @param  NotificationGroup  $group  The group.
     * @param  bool  $enabled  Whether they are to be sent.
     * @return int|Refusal How many changed; a refusal with code `unavailable` while another change of one of
     *                     them is still being saved, and then none changed.
     */
    public function setGroup(NotificationGroup $group, bool $enabled): int|Refusal;
}
