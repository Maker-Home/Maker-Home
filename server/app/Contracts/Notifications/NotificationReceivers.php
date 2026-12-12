<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;

/**
 * Who a hook's notification tells, and with what values (docs/design.md NTF-1): named by a
 * {@see NotificationEntry} that a hook causes, made by the container when the hook is worked, so it takes
 * its collaborators by its constructor. It reads what the hook is about as it stands now and writes
 * nothing.
 */
interface NotificationReceivers
{
    /**
     * The recipients of one hook's notification; none when what it named is gone.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     * @return list<NotificationTarget>
     */
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array;
}
