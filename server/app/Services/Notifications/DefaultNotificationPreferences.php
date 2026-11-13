<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;

/**
 * The preferences every person has until they can choose (docs/design.md NTF-3): every notification
 * wanted, on its own channels in its own order. Choosing is a later phase; this is the reader the
 * sender asks meanwhile.
 */
final readonly class DefaultNotificationPreferences implements NotificationPreferences
{
    /**
     * Every notification is wanted.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function wants(Person $person, NotificationEntry $entry): bool
    {
        return true;
    }

    /**
     * The notification's own channels, in its order.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function channels(Person $person, NotificationEntry $entry): array
    {
        return $entry->channels;
    }
}
