<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Models\People\Person;
use App\Support\Notifications\NotificationEntry;

/**
 * What a person chose for each type of notification, read from their recorded choices (NTF-3): a
 * notification they made no choice for is wanted on its own channels, in its own order. What the choice
 * means for a notice that may not be switched off, or one that goes everywhere, is the one decider of
 * channels' to apply ({@see ChannelChoice}).
 */
final readonly class RecordedNotificationPreferences implements NotificationPreferences
{
    /**
     * @param  NotificationPreferenceRepository  $repository  The recorded choices.
     */
    public function __construct(private NotificationPreferenceRepository $repository) {}

    /**
     * Whether the person wants the notification: yes unless they switched it off.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function isWanted(Person $person, NotificationEntry $entry): bool
    {
        $choice = $this->repository->choiceOf($person, $entry);

        return $choice === null || $choice->isWanted();
    }

    /**
     * The channels they chose, those still the notification's own, in their order; its own where they
     * chose none.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     */
    #[\Override]
    public function getChannels(Person $person, NotificationEntry $entry): array
    {
        $choice = $this->repository->choiceOf($person, $entry);

        return $choice === null ? $entry->channels : array_values(array_filter($choice->chosenChannels(), $entry->uses(...)));
    }
}
