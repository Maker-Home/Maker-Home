<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Channel;
use App\Models\People\Person;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * The one decider of which channels a notification may use for one recipient, in the order they are
 * tried (docs/design.md NTF-3, NTF-6, NTF-7, NTF-9, MSG-6).
 *
 * From the catalogue's channels: a notice that goes everywhere takes them all, whatever the person
 * chose; any other takes the person's choice, and one that may not be switched off takes its own when
 * they chose none, so at least one stays on. A notification a person may switch off and did is sent
 * on none, and neither is one past the day's cap. Of what is left, a channel is kept only where the
 * recipient has an address on it that is not on the do-not-send list.
 */
final readonly class ChannelChoice
{
    /**
     * @param  NotificationPreferences  $preferences  What the person chose.
     * @param  Destinations  $destinations  The recipient's addresses.
     * @param  DoNotSend  $doNotSend  The do-not-send list.
     * @param  MessageRecords  $records  What the person was sent today.
     * @param  NotificationCatalogue  $catalogue  Which notifications are optional.
     * @param  SettingsReader  $settings  The cap.
     */
    public function __construct(
        private NotificationPreferences $preferences,
        private Destinations $destinations,
        private DoNotSend $doNotSend,
        private MessageRecords $records,
        private NotificationCatalogue $catalogue,
        private SettingsReader $settings,
    ) {}

    /**
     * The channels it may use for this recipient, in the order they are tried.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     * @return list<Channel>
     */
    public function allowed(NotificationEntry $entry, NotificationTarget $target): array
    {
        $recipient = $target->recipient;
        $person = $recipient->person;
        if ($person === null) {
            $candidates = $entry->channels;
        } elseif ($entry->everywhere) {
            $candidates = $entry->channels;
        } else {
            if ($entry->canBeTurnedOff && ! $this->preferences->wants($person, $entry)) {
                return [];
            }
            $candidates = array_values(array_filter($this->preferences->channels($person, $entry), $entry->uses(...)));
            if ($candidates === [] && ! $entry->canBeTurnedOff) {
                $candidates = $entry->channels;
            }
            if ($candidates !== [] && $entry->canBeTurnedOff && $this->overCap($person)) {
                return [];
            }
        }

        return array_values(array_filter($candidates, fn (Channel $channel): bool => $this->works($channel, $recipient)));
    }

    /**
     * Whether the recipient has an address on the channel that is not on the do-not-send list.
     *
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  The recipient.
     */
    public function works(Channel $channel, Recipient $recipient): bool
    {
        $destination = $this->destinations->for($channel, $recipient);

        return $destination !== null && ($destination->address === null || $this->doNotSend->reasonFor($destination->address) === null);
    }

    /**
     * Whether the person has had the day's number of notifications they may switch off.
     *
     * @param  Person  $person  The person.
     */
    private function overCap(Person $person): bool
    {
        $optional = array_map(
            static fn (NotificationEntry $entry): string => $entry->key,
            array_values(array_filter($this->catalogue->all(), static fn (NotificationEntry $entry): bool => $entry->canBeTurnedOff)),
        );

        return $this->records->sentToday($person, $optional) >= $this->settings->integer(NotificationSettings::OPTIONAL_PER_DAY);
    }
}
