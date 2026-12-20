<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\NotificationGroup;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * Every notification on, as every test's application has it (docs/design.md NTF-1, MIG-42): the tests of what
 * a notice does are written of a system whose notifications are on, as it runs once the move reaches each
 * part. Turning one changes nothing, and refuses one that is always enabled as the real switches do. A test of
 * the switches themselves puts the real ones back.
 */
final readonly class AllNotificationsEnabled implements NotificationSwitches
{
    /**
     * Whether the notification is sent: always.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function isEnabled(NotificationEntry $entry): bool
    {
        return true;
    }

    /**
     * Every notification on.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, bool> By each notification's key.
     */
    #[\Override]
    public function enabledOfEach(array $entries): array
    {
        $enabled = [];
        foreach ($entries as $entry) {
            $enabled[$entry->key] = true;
        }

        return $enabled;
    }

    /**
     * Nothing to turn, but one that is always enabled is refused.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  bool  $enabled  Whether it is to be sent.
     * @return true|Refusal A refusal with code `invalidArgument` for one that is always enabled.
     */
    #[\Override]
    public function set(NotificationEntry $entry, bool $enabled): true|Refusal
    {
        return $entry->alwaysEnabled ? new Refusal(RefusalCode::InvalidArgument, 'This notification is always sent and cannot be turned off.', 'The notification is always enabled, so it has no switch.') : true;
    }

    /**
     * Nothing to turn.
     *
     * @param  NotificationGroup  $group  The group.
     * @param  bool  $enabled  Whether they are to be sent.
     * @return int None changed.
     */
    #[\Override]
    public function setGroup(NotificationGroup $group, bool $enabled): int
    {
        return 0;
    }
}
