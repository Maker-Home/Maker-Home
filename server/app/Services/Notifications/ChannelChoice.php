<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\People\NotWorkingReason;
use App\Models\People\Person;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStepChannels;

/**
 * The one decider of which channels a notification may use for one recipient, in the order they are
 * tried (docs/design.md NTF-3, NTF-6, NTF-7, NTF-9, MSG-6, SEC-14, R79, R80).
 *
 * From the catalogue's channels, or, for a step of a sequence being sent, the step's own channels of
 * them ({@see SequenceStepChannels}): a notice that goes everywhere takes them all, whatever the person
 * chose; any other takes the person's choice, and one that may not be switched off takes its own when
 * they chose none or none they chose works, so at least one stays on. A notice to one address of the
 * person's goes by email, whatever they chose. A notification a person may switch off and did is sent
 * on none, and neither is one past the day's cap. Of what is left, a channel is kept only where the
 * recipient has an address on it that works for this notice ({@see works()}). A text works only for the
 * notices D94 names ({@see TextNotice}), only in the decent hours ({@see TextHours}), and only to a
 * number the person confirmed and consented to texts at, which is the only text address they have.
 */
final readonly class ChannelChoice
{
    /**
     * @param  NotificationPreferences  $preferences  What the person chose.
     * @param  Destinations  $destinations  The recipient's addresses.
     * @param  DoNotSend  $doNotSend  The do-not-send list.
     * @param  MessageRecords  $records  What the person and the address were sent today.
     * @param  NotificationCatalogue  $catalogue  Which notifications are optional.
     * @param  SettingsReader  $settings  The caps.
     * @param  SequenceStepChannels  $stepChannels  The channels of a step of a sequence being sent.
     * @param  TextHours  $textHours  Whether a text may be sent now.
     */
    public function __construct(
        private NotificationPreferences $preferences,
        private Destinations $destinations,
        private DoNotSend $doNotSend,
        private MessageRecords $records,
        private NotificationCatalogue $catalogue,
        private SettingsReader $settings,
        private SequenceStepChannels $stepChannels,
        private TextHours $textHours,
    ) {}

    /**
     * The channels it may use for this recipient, in the order they are tried.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     * @param  ?string  $origin  What caused it, where it is sent for a cause, so that a message already
     *                           recorded for it is not held to the day's cap a second time.
     * @return list<Channel>
     */
    public function allowed(NotificationEntry $entry, NotificationTarget $target, ?string $origin = null): array
    {
        $recipient = $target->recipient;
        $person = $recipient->person;
        $works = fn (Channel $channel): bool => $this->works($entry, $channel, $recipient, $origin);
        $own = array_values(array_filter($this->stepChannels->of($origin) ?? $entry->channels, $entry->uses(...)));
        $isOwn = static fn (Channel $channel): bool => in_array($channel, $own, true);
        if ($person === null || $entry->everywhere) {
            $candidates = $own;
        } elseif ($recipient->email !== null) {
            $candidates = $isOwn(Channel::Email) ? [Channel::Email] : [];
        } else {
            if ($entry->canBeTurnedOff && ! $this->preferences->wants($person, $entry)) {
                return [];
            }
            $candidates = array_values(array_filter($this->preferences->channels($person, $entry), $isOwn));
            if (! $entry->canBeTurnedOff && array_filter($candidates, $works) === []) {
                $candidates = $own;
            }
            if ($candidates !== [] && $entry->canBeTurnedOff && $this->overCap($person)) {
                return [];
            }
        }

        return array_values(array_filter($candidates, $works));
    }

    /**
     * Whether the recipient has an address on the channel that works for this notice. A text works only
     * for a notice D94 names and only in the decent hours. An address on the
     * do-not-send list works only for a link the person asked for on the sign-in pages, and, when it was
     * listed for a complaint, for a notice that goes everywhere; one listed for failing gets nothing else
     * (MSG-6, R79). An email address not known to be the person's works until it has had the day's
     * number of messages (SEC-14, R80). The cap is applied once, when a message is first recorded: a
     * message already recorded for the same cause, notification, recipient and channel, waiting to be
     * tried again, is not counted against itself.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  The recipient.
     * @param  ?string  $origin  What caused it, where it is sent for a cause.
     */
    public function works(NotificationEntry $entry, Channel $channel, Recipient $recipient, ?string $origin = null): bool
    {
        if ($channel === Channel::Text && (! TextNotice::allows($entry->key) || ! $this->textHours->decentNow())) {
            return false;
        }
        $destination = $this->destinations->for($channel, $recipient);
        if ($destination === null) {
            return false;
        }
        $address = $destination->address;
        if ($address === null) {
            return true;
        }
        $listed = $this->doNotSend->reasonFor($address);
        if ($listed !== null && ! $entry->askedFor && ! ($entry->everywhere && $listed === NotWorkingReason::Complained)) {
            return false;
        }

        if ($destination->confirmed || ($origin !== null && $this->records->findByDedupe(MessageDelivery::dedupeKey($origin, $entry->key, $recipient, $channel)) !== null)) {
            return true;
        }

        return $this->records->toAddressToday($address) < $this->settings->integer(NotificationSettings::UNCONFIRMED_PER_DAY);
    }

    /**
     * Whether the recipient can be reached on the channel by what the system sends by itself: they have
     * an address on it that is not on the do-not-send list. A day's cap, which ends with the day, is not
     * asked.
     *
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  The recipient.
     */
    public function reaches(Channel $channel, Recipient $recipient): bool
    {
        $destination = $this->destinations->for($channel, $recipient);

        return $destination !== null && ($destination->address === null || $this->doNotSend->reasonFor($destination->address) === null);
    }

    /**
     * Which of some people can be reached on a channel by what the system sends by itself, as
     * {@see reaches()} answers for one, in a few reads for them all.
     *
     * @param  Channel  $channel  A channel a message to one person goes on.
     * @param  list<Person>  $people  The people.
     * @return array<int, bool> By the people's row keys, every person given.
     */
    public function reachesEach(Channel $channel, array $people): array
    {
        $addresses = $this->destinations->addressesOf($channel, $people);
        $listed = $this->doNotSend->listedAmong(array_values($addresses));
        $reached = [];
        foreach ($people as $person) {
            $address = $addresses[$person->id] ?? null;
            $reached[$person->id] = $address !== null && ! in_array(mb_strtolower($address), $listed, true);
        }

        return $reached;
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
