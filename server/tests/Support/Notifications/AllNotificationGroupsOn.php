<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\NotificationGroups;
use App\Enums\Notifications\NotificationGroup;

/**
 * Every group of notifications on, as every test's application has it (docs/design.md NTF-1, MIG-42): the
 * tests of what a notice does are written of a system whose groups are on, as it runs once the move reaches
 * each part, whatever settings a test gives. A test of the switches themselves puts the real ones back.
 */
final readonly class AllNotificationGroupsOn implements NotificationGroups
{
    /**
     * Whether the notifications of a group are sent: always.
     *
     * @param  NotificationGroup  $group  The group.
     */
    #[\Override]
    public function isOn(NotificationGroup $group): bool
    {
        return true;
    }
}
