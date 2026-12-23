<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\SuppressionList;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TextNotice;
use App\Enums\People\SuppressionReason;
use App\Models\People\Person;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStepChannels;

/**
 * The one decider of which channels a notification may use for one recipient, in the order they are tried
 * (NTF-3, NTF-6, NTF-7, NTF-9, MSG-6, MSG-9, SEC-14).
 *
 * The channels are the catalogue's, or a sequence step's own ({@see SequenceStepChannels}); outside a
 * sequence the step is the notification itself. A channel no transport on carries is never offered, and a
 * channel is used only where the recipient has an address on it that works for this notice: a text only
 * for the notices MSG-9 names, in the decent hours, to the one number the person confirmed and consented
 * at. A notice that goes everywhere takes every channel of its own whatever the person chose, a text only
 * in a step that names text; a notice to one address of the person's goes by email; a notice to an address
 * that is no person's goes by email or not at all, as the address's day's cap and the do-not-send list
 * allow. Any other follows the person's choice, read for each step: one they may switch off goes on the
 * chosen channels the step names and never falls back; one they may not switch off is never silent while
 * the system can reach them, going first on a chosen channel that works, then on the step's own channels,
 * then on the notification's others still untried, a text again only in a step that names it. The next
 * channel after a failure at hand-over is the next in that order, so nobody is sent on a channel against
 * their choice while a channel they chose works.
 */
final readonly class ChannelChoice
{
    /**
     * @param  NotificationPreferences  $preferences  What the person chose.
     * @param  Destinations  $destinations  The recipient's addresses.
     * @param  SuppressionList  $doNotSend  The do-not-send list.
     * @param  MessageRecords  $records  What the person and the address were sent today.
     * @param  NotificationCatalogue  $catalogue  Which notifications are optional.
     * @param  SettingsReader  $settings  The caps.
     * @param  SequenceStepChannels  $stepChannels  The channels of a step of a sequence being sent.
     * @param  TextHours  $textHours  Whether a text may be sent now.
     * @param  MessageTransports  $transports  Whether a transport on carries a channel.
     */
    public function __construct(
        private NotificationPreferences $preferences,
        private Destinations $destinations,
        private SuppressionList $doNotSend,
        private MessageRecords $records,
        private NotificationCatalogue $catalogue,
        private SettingsReader $settings,
        private SequenceStepChannels $stepChannels,
        private TextHours $textHours,
        private MessageTransports $transports,
    ) {}

    /**
     * The channels it may use for this recipient, in the order they are tried: the first is sent on, and
     * each next one is tried when the one before it fails at hand-over. In a step being sent from one of
     * the channels it goes on together ({@see SequenceStepChannels::during()}), that channel comes first.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     * @param  ?string  $origin  What caused it, where it is sent for a cause, so that a message already
     *                           recorded for it is not held to the day's cap a second time.
     * @return list<Channel>
     */
    public function allowed(NotificationEntry $entry, NotificationTarget $target, ?string $origin = null): array
    {
        $order = $this->plan($entry, $target, $origin)['order'];
        $start = $this->stepChannels->startOf($origin);
        if ($start === null || ! in_array($start, $order, true)) {
            return $order;
        }
        if ($entry->everywhere) {
            // A step's send from one of its channels goes on that one alone, so each goes once (PAY-23).
            return [$start];
        }

        return [$start, ...array_values(array_filter($order, static fn (Channel $channel): bool => $channel !== $start))];
    }

    /**
     * The channels a step of a sequence goes on together for this recipient, each sent on its own and
     * falling back in the order {@see allowed()} gives (PAY-23): every channel the person chose that the
     * step names; where none of those works, for a notice that may not be switched off, the first chosen
     * one that works, or failing that every channel of the step's own that works, or failing that the
     * first of the notification's others. A notice that goes everywhere, or to one address, or to no
     * person, goes together on every channel it may use.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     * @param  ?string  $origin  The step's origin.
     * @return list<Channel>
     */
    public function sentTogether(NotificationEntry $entry, NotificationTarget $target, ?string $origin = null): array
    {
        return $this->plan($entry, $target, $origin)['together'];
    }

    /**
     * Whether the recipient has an address on the channel that works for this notice. A channel no
     * transport on carries works for nobody, and is asked before the address is read (NTF-6). A text works
     * only for a notice {@see TextNotice} names, and only in the decent hours unless the person asked for
     * it, as they ask for the code that confirms their number. An address on the do-not-send list works
     * only for a link the person asked for on the sign-in pages, and, when it was listed for a complaint,
     * for a security notice that goes everywhere, which a notice about payments that goes everywhere is
     * not; one listed for failing gets nothing else (MSG-6). An email address not known to be the person's
     * works until it has had the day's number of messages (SEC-14). The cap is applied once, when a message
     * is first recorded: a message already recorded for the same cause, notification, recipient and
     * channel, waiting to be tried again, is not counted against itself.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  The recipient.
     * @param  ?string  $origin  What caused it, where it is sent for a cause.
     */
    public function works(NotificationEntry $entry, Channel $channel, Recipient $recipient, ?string $origin = null): bool
    {
        if ($channel === Channel::Text && (! TextNotice::allows($entry->key) || (! $entry->askedFor && ! $this->textHours->decentNow()))) {
            return false;
        }
        if (! $this->transports->carried($channel)) {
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
        $listed = $this->doNotSend->getReason($address);
        if ($listed !== null && ! $entry->askedFor && ! ($entry->everywhere && $entry->security && $listed === SuppressionReason::Complained)) {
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

        return $destination !== null && ($destination->address === null || $this->doNotSend->getReason($destination->address) === null);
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
        $listed = $this->doNotSend->listSuppressed(array_values($addresses));
        $reached = [];
        foreach ($people as $person) {
            $address = $addresses[$person->id] ?? null;
            $reached[$person->id] = $address !== null && ! in_array(mb_strtolower($address), $listed, true);
        }

        return $reached;
    }

    /**
     * What {@see allowed()} and {@see sentTogether()} answer: the channels a step goes on together, and the
     * order every channel is tried in.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  NotificationTarget  $target  The recipient.
     * @param  ?string  $origin  What caused it.
     * @return array{together: list<Channel>, order: list<Channel>}
     */
    private function plan(NotificationEntry $entry, NotificationTarget $target, ?string $origin): array
    {
        $recipient = $target->recipient;
        $person = $recipient->person;
        $named = $this->stepChannels->of($origin);
        $step = $named === null ? $entry->channels : array_values(array_filter($named, $entry->uses(...)));
        $working = [];
        foreach ($entry->channels as $channel) {
            $working[$channel->value] = $this->works($entry, $channel, $recipient, $origin);
        }
        $works = static fn (Channel $channel): bool => $working[$channel->value] ?? false;
        $inStep = static fn (Channel $channel): bool => in_array($channel, $step, true);
        if ($recipient->isAddressAlone()) {
            $channels = $inStep(Channel::Email) && $works(Channel::Email) ? [Channel::Email] : [];

            return ['together' => $channels, 'order' => $channels];
        }
        if ($person === null || $entry->everywhere || $recipient->email !== null) {
            $channels = match (true) {
                $person === null => $step,
                // Every channel of the notice, in a step of a sequence too, but a text only in a step that names
                // it, and never outside a sequence, as an admin's reminder is sent (NTF-4, NTF-9, MSG-9).
                $entry->everywhere => array_values(array_filter($entry->channels, static fn (Channel $channel): bool => $channel !== Channel::Text || ($named !== null && $inStep(Channel::Text)))),
                default => array_values(array_filter([Channel::Email], $inStep)),
            };
            $channels = array_values(array_filter($channels, $works));

            return ['together' => $channels, 'order' => $channels];
        }
        if ($entry->canBeTurnedOff && ! $this->preferences->isWanted($person, $entry)) {
            return ['together' => [], 'order' => []];
        }
        $chosen = $this->preferences->getChannels($person, $entry);
        $chosenInStep = array_values(array_filter($chosen, $inStep));
        $sent = array_values(array_filter($chosenInStep, $works));
        if ($entry->canBeTurnedOff) {
            if ($chosenInStep !== [] && $this->overCap($person)) {
                return ['together' => [], 'order' => []];
            }

            return ['together' => $sent, 'order' => $sent];
        }
        // A text goes only in a step that names it (MSG-9).
        $textAllowed = static fn (Channel $channel): bool => $channel !== Channel::Text || $inStep(Channel::Text);
        $chosenElsewhere = array_values(array_filter($chosen, static fn (Channel $channel): bool => ! $inStep($channel) && $textAllowed($channel) && $works($channel)));
        $stepOwn = array_values(array_filter($step, $works));
        $others = array_values(array_filter($entry->channels, static fn (Channel $channel): bool => ! $inStep($channel) && $textAllowed($channel) && $works($channel)));
        $order = [];
        foreach ([...$sent, ...$chosenElsewhere, ...$stepOwn, ...$others] as $channel) {
            if (! in_array($channel, $order, true)) {
                $order[] = $channel;
            }
        }
        $together = match (true) {
            $sent !== [] => $sent,
            $chosenElsewhere !== [] => [$chosenElsewhere[0]],
            $stepOwn !== [] => $stepOwn,
            default => array_slice($others, 0, 1),
        };

        return ['together' => $together, 'order' => $order];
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
