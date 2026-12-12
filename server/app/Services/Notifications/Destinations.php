<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\TextConsents;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Notifications\Channel;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;

/**
 * Where a message to a recipient goes on one channel (docs/design.md MSG-1, SLK-2, SEC-14): by email,
 * the address the recipient names or else the one the person's messages go to; by direct message, the
 * person's account at the first transport in use that carries chat; to a destination, the destination at its
 * transport; by text, the number the person may be texted at now, which they confirmed and consented to
 * texts at ({@see TextConsents}), by the transport texts go by; to one number named, by text and by no
 * other channel, that number, not known to be the person's, since the text confirms it. An email address
 * alone, that is no person's, goes by email and nothing else, and is never known to be anyone's (SEC-14).
 * An email address is known to be the person's when it is one of their contact points that
 * was confirmed or that they sign in with, or either address of their latest change of sign-in address;
 * any other, an address named that is no longer on file among them, is not (R80, MEM-21). It is the one decider of that, for the address a chat account is matched by too.
 * Whether the address is on the do-not-send list is not asked here.
 */
final readonly class Destinations
{
    /**
     * @param  PersonRepository  $people  A person's email address.
     * @param  ChatAccountService  $chatAccounts  A person's chat accounts.
     * @param  MessageTransports  $transports  Which transports are in use.
     * @param  TextConsents  $textConsents  The number a person may be texted at.
     * @param  SignInAddressRepository  $signInAddresses  A person's latest change of sign-in address.
     */
    public function __construct(
        private PersonRepository $people,
        private ChatAccountService $chatAccounts,
        private MessageTransports $transports,
        private TextConsents $textConsents,
        private SignInAddressRepository $signInAddresses,
    ) {}

    /**
     * Where it goes; null when the recipient has no address on the channel.
     *
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  The recipient.
     */
    public function for(Channel $channel, Recipient $recipient): ?Destination
    {
        $person = $recipient->person;
        if ($channel === Channel::ChatChannel) {
            $destination = $recipient->destination;
            $plugin = $destination === null ? null : $this->transports->installed($destination->pluginId);

            return $destination === null || $plugin?->recordId === null ? null : new Destination(null, $destination->destination, $plugin->recordId);
        }
        if ($person === null) {
            return $recipient->isAddressAlone() && $channel === Channel::Email ? new Destination((string) $recipient->email, null, null, false) : null;
        }
        if ($recipient->phone !== null) {
            // A text to one number named goes there alone, and nobody has confirmed it yet.
            return $channel === Channel::Text ? new Destination($recipient->phone, null, null, false) : null;
        }
        if ($channel === Channel::Email) {
            $address = $recipient->email ?? $this->people->getEmail($person)?->value;

            return $address === null ? null : new Destination($address, null, null, $this->isKnown($person, $address));
        }
        if ($recipient->email !== null) {
            // A notice to one address of the person's goes to that address alone.
            return null;
        }
        if ($channel === Channel::Text) {
            $number = $this->textConsents->findNumber($person);

            return $number === null ? null : new Destination($number, null, null);
        }
        foreach ($this->chatAccounts->getAccounts($person) as $account) {
            if ($this->transports->onByRecord($account->plugin_id, $channel) !== null) {
                return new Destination($account->account, null, $account->plugin_id);
            }
        }

        return null;
    }

    /**
     * The address a message to each of some people alone goes to on a channel, as {@see for()} gives it
     * for one, in one read for them all: a person has no destination of their own.
     *
     * @param  Channel  $channel  The channel.
     * @param  list<Person>  $people  The people.
     * @return array<int, string> By the people's row keys; a person with no address on the channel is not there.
     */
    public function addressesOf(Channel $channel, array $people): array
    {
        $addresses = [];
        if ($channel === Channel::Email) {
            foreach ($this->people->getEmailsByPerson($people) as $personKey => $point) {
                $addresses[$personKey] = $point->value;
            }
        } elseif ($channel === Channel::ChatDirectMessage) {
            $carries = [];
            foreach ($this->chatAccounts->ofEach($people) as $personKey => $accounts) {
                foreach ($accounts as $account) {
                    if ($carries[$account->plugin_id] ??= $this->transports->onByRecord($account->plugin_id, $channel) !== null) {
                        $addresses[$personKey] = $account->account;

                        break;
                    }
                }
            }
        }

        return $addresses;
    }

    /**
     * The email address known to be the person's that stands for them: the one they sign in with, else the
     * one their messages go to where it was confirmed, else another they confirmed; null when none is.
     *
     * @param  Person  $person  The person.
     */
    public function knownEmail(Person $person): ?string
    {
        return $this->knownEmailsOf([$person])[$person->id] ?? null;
    }

    /**
     * The email address known to be each of some people's, as {@see knownEmail()} answers for one: their
     * ways to reach them read once for them all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, string> By the people's row keys; a person with none is not there.
     */
    public function knownEmailsOf(array $people): array
    {
        $emails = [];
        foreach ($this->people->getContactPointsByPerson($people) as $personId => $points) {
            $known = [];
            foreach ($points as $point) {
                if ($point->type === ContactPointType::Email && ($point->for_sign_in || $point->confirmed_at !== null)) {
                    $known[$point->for_sign_in ? 0 : ($point->for_messages ? 1 : 2)] ??= $point->value;
                }
            }
            ksort($known);
            if ($known !== []) {
                $emails[$personId] = reset($known);
            }
        }

        return $emails;
    }

    /**
     * Whether an email address is one known to be the person's: a contact point of theirs, ignoring case,
     * that was confirmed or that they sign in with; or either address of their latest change of sign-in
     * address, so the notice of it and the undo's link reach the old address whatever is left on the
     * record and whatever else it was sent that day (MEM-21).
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address.
     */
    private function isKnown(Person $person, string $address): bool
    {
        foreach ($this->people->getContactPoints($person) as $point) {
            if ($point->type === ContactPointType::Email && mb_strtolower($point->value) === mb_strtolower($address) && ($point->for_sign_in || $point->confirmed_at !== null)) {
                return true;
            }
        }
        $change = $this->signInAddresses->findLatestChange($person);

        return $change !== null && in_array(mb_strtolower($address), [mb_strtolower((string) $change->previous_address), mb_strtolower($change->address)], true);
    }
}
