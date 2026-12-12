<?php

declare(strict_types=1);

namespace App\Services\Notifications\Receivers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationWordings;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;

/**
 * Who a post to destinations tells (docs/design.md NTF-1, NTF-5, SLK-5, SLK-9): each destination an
 * admin set for the notification, filled with the organization's name, when it happened, and each fact
 * of the hook that the notification names as a parameter. Nothing about a person is read: a post never
 * carries what is personal, and the catalogue refuses a notice to people on a destination.
 */
final readonly class EntryDestinations implements NotificationReceivers
{
    /**
     * @param  NotificationWordings  $wordings  The destinations set for it.
     * @param  NoticeValues  $values  The organization's name and the time.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private NoticeValues $values,
    ) {}

    /**
     * Every destination set for it; none when no destination is set.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $values = $this->values->general($hook);
        foreach ($hook->details as $name => $fact) {
            if (array_key_exists($name, $entry->samples) && (is_string($fact) || is_int($fact))) {
                $values[$name] = (string) $fact;
            }
        }

        return array_map(static fn (TransportDestination $destination): NotificationTarget => new NotificationTarget(Recipient::destination($destination), $values), $this->wordings->destinationsOf($entry));
    }
}
