<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;

/**
 * Preferences a test chooses for everyone (docs/design.md NTF-3): the notifications switched off, and
 * the channels chosen for one, in order. Anything not chosen is the notification's own default.
 */
final class ChosenPreferences implements NotificationPreferences
{
    /** @var list<string> The keys switched off. */
    public array $off = [];

    /** @var array<string, list<Channel>> The channels chosen, by key. */
    public array $channels = [];

    /**
     * Whether the notification is wanted: unless it was switched off.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function isWanted(Person $person, NotificationEntry $entry): bool
    {
        return ! in_array($entry->key, $this->off, true);
    }

    /**
     * The channels chosen, or the notification's own.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function getChannels(Person $person, NotificationEntry $entry): array
    {
        return $this->channels[$entry->key] ?? $entry->channels;
    }
}
