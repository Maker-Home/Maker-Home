<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;

/**
 * What a person chose for each type of notification (docs/design.md NTF-3): whether they want it at all,
 * and on which of its channels, in their order. It only answers what they chose: that a notification
 * that cannot be switched off still goes, on at least one channel, and that some go everywhere whatever
 * was chosen (NTF-9), is the sender's to apply.
 */
interface NotificationPreferences
{
    /**
     * Whether the person wants the notification.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    public function isWanted(Person $person, NotificationEntry $entry): bool;

    /**
     * The channels the person wants it on, in the order they want them tried: some of the
     * notification's own.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @return list<Channel>
     */
    public function getChannels(Person $person, NotificationEntry $entry): array;
}
