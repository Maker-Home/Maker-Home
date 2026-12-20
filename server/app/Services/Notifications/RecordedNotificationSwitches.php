<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationSwitches;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\NotificationGroup;
use App\Models\Notifications\NotificationSwitch;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether each notification is on for the whole organization, as an admin left it (docs/design.md NTF-1,
 * MIG-42): a row for each notification an admin turned, and a notification with none is off. One that is always
 * enabled is on, and its switch is never read or written. A group's notifications are the catalogue's
 * notifications in that group.
 *
 * A change of a notification takes the lock every change of it takes, the check of a write's `If-Match`
 * among them ({@see NotificationWordings::lockToChange()}), so two changes of it at once are taken one after
 * the other and the second finds the row the first made. A group's change takes its notifications' locks in
 * key order, so it waits for no change that waits for it.
 */
final readonly class RecordedNotificationSwitches implements NotificationSwitches
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  NotificationCatalogue  $catalogue  The notifications, a group's among them.
     * @param  NotificationWordings  $wordings  Holds the lock of a change of a notification.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NotificationCatalogue $catalogue,
        private NotificationWordings $wordings,
    ) {}

    /**
     * Whether the notification is sent: always for one that is always enabled, otherwise its switch, off where
     * it has none.
     *
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function isEnabled(NotificationEntry $entry): bool
    {
        if ($entry->alwaysEnabled) {
            return true;
        }

        return NotificationSwitch::query()->where('notification_key', $entry->key)->value('enabled') === true;
    }

    /**
     * Whether each notification is sent, the switches read in one query.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, bool> By each notification's key.
     */
    #[\Override]
    public function enabledOfEach(array $entries): array
    {
        $switched = array_values(array_map(static fn (NotificationEntry $entry): string => $entry->key, array_filter($entries, static fn (NotificationEntry $entry): bool => ! $entry->alwaysEnabled)));
        $on = $switched === [] ? [] : NotificationSwitch::query()->whereIn('notification_key', $switched)->where('enabled', true)->pluck('notification_key')->all();
        $enabled = [];
        foreach ($entries as $entry) {
            $enabled[$entry->key] = $entry->alwaysEnabled || in_array($entry->key, $on, true);
        }

        return $enabled;
    }

    /**
     * Turn a notification on or off, writing only where that changes it.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  bool  $enabled  Whether it is to be sent.
     * @return true|Refusal A refusal with code `invalidArgument` for one that is always enabled; `unavailable`
     *                      while another change of it is still being saved.
     */
    #[\Override]
    public function set(NotificationEntry $entry, bool $enabled): true|Refusal
    {
        if ($entry->alwaysEnabled) {
            return new Refusal(RefusalCode::InvalidArgument, 'This notification is always sent and cannot be turned off.', 'The notification is always enabled, so it has no switch.');
        }

        return $this->connections->connection()->transaction(function () use ($entry, $enabled): true|Refusal {
            if (! $this->wordings->lockToChange($entry)) {
                return self::busy();
            }
            $this->keep($entry, $enabled);

            return true;
        });
    }

    /**
     * Turn every notification of a group that has a switch on or off, in one transaction.
     *
     * @param  NotificationGroup  $group  The group.
     * @param  bool  $enabled  Whether they are to be sent.
     * @return int|Refusal How many changed; a refusal with code `unavailable` while another change of one of
     *                     them is still being saved, and then none changed.
     */
    #[\Override]
    public function setGroup(NotificationGroup $group, bool $enabled): int|Refusal
    {
        $entries = array_values(array_filter($this->catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->group === $group && ! $entry->alwaysEnabled));
        usort($entries, static fn (NotificationEntry $one, NotificationEntry $other): int => strcmp($one->key, $other->key));

        return $this->connections->connection()->transaction(function () use ($entries, $enabled): int|Refusal {
            foreach ($entries as $entry) {
                if (! $this->wordings->lockToChange($entry)) {
                    return self::busy();
                }
            }
            $changed = 0;
            foreach ($entries as $entry) {
                $changed += $this->keep($entry, $enabled) ? 1 : 0;
            }

            return $changed;
        });
    }

    /**
     * Keep a notification's switch, under its lock: a row made or changed only where it changes the switch.
     *
     * @param  NotificationEntry  $entry  The notification, which has a switch.
     * @param  bool  $enabled  Whether it is to be sent.
     * @return bool Whether it changed.
     */
    private function keep(NotificationEntry $entry, bool $enabled): bool
    {
        $row = NotificationSwitch::query()->where('notification_key', $entry->key)->lockForUpdate()->first();
        if (($row->enabled ?? false) === $enabled) {
            return false;
        }
        $row ??= new NotificationSwitch(['notification_key' => $entry->key]);
        $row->enabled = $enabled;
        $row->save();

        return true;
    }

    /**
     * The refusal of a change while another change of the notification holds its lock past the wait.
     */
    private static function busy(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Another change of this notification is still being saved. Try again shortly.', 'Another change of the notification held it for longer than the wait.');
    }
}
