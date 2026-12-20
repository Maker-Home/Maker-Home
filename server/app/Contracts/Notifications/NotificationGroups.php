<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notifications\NotificationGroup;

/**
 * Whether a group of notifications is on for the whole organization (docs/design.md NTF-1, MIG-42): the one
 * place the notifier asks before it sends a notice of a group. A group is off until an admin turns it on, so
 * nothing is sent while the system the move leaves still carries that part of the business.
 */
interface NotificationGroups
{
    /**
     * Whether the notifications of a group are sent.
     *
     * @param  NotificationGroup  $group  The group.
     */
    public function isOn(NotificationGroup $group): bool;
}
