<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\PersonRecords;
use App\Enums\MailingLists\MailingListType;
use App\Enums\People\ContactPointType;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\Destinations;
use App\Support\MailingLists\ListRecipient;
use App\Support\PeopleSets\PeopleSets;
use Psr\Clock\ClockInterface;

/**
 * Who a message to mailing lists goes to now (docs/design.md MSG-3, MSG-4, MSG-5, MSG-6; decision 48 of the
 * plan): the service a broadcast asks for its recipients, and what a list's size and members are.
 *
 * Worked out when asked, never kept (P6). A subscribed list gives the addresses subscribed to it now; a
 * computed list gives, for each person in its set now, the email address known to be theirs: the one their
 * messages go to where they confirmed it or sign in with it, else the one they sign in with, else another
 * they confirmed; a person with none is given nobody, since nothing is sent to an address that may be
 * anyone's. Of those, an address unsubscribed from the list, or from every list, is left out
 * ({@see ListSubscriptions}), and so is one on the do-not-send list (MSG-6). Several lists together give
 * each address once. A retired list gives nobody.
 */
final readonly class MailingListRecipients
{
    /**
     * @param  ListSubscriptions  $subscriptions  Who is subscribed and unsubscribed.
     * @param  PeopleSets  $sets  Who is in a computed list's set.
     * @param  PersonRecords  $people  The address each person's messages go to.
     * @param  Destinations  $destinations  The address known to be a person's otherwise.
     * @param  DoNotSend  $doNotSend  The addresses nothing goes to.
     * @param  ClockInterface  $clock  The moment a set is asked about.
     */
    public function __construct(
        private ListSubscriptions $subscriptions,
        private PeopleSets $sets,
        private PersonRecords $people,
        private Destinations $destinations,
        private DoNotSend $doNotSend,
        private ClockInterface $clock,
    ) {}

    /**
     * The addresses a message to some lists goes to now, each once, in the order the lists give them.
     *
     * @param  list<MailingList>  $lists  The lists.
     * @return list<ListRecipient>
     */
    public function of(array $lists): array
    {
        $recipients = $this->onLists($lists);
        $listed = $this->doNotSend->listedAmong(array_keys($recipients));

        return array_values(array_filter($recipients, static fn (ListRecipient $recipient): bool => ! in_array($recipient->address, $listed, true)));
    }

    /**
     * The people on record a message to some lists is for now, each once, in the order the lists give
     * them, as a broadcast by text asks (MSG-4, D206): of a computed list, each person in its set whose address
     * is not unsubscribed from it; of a subscribed list, each person on record whose known address is
     * subscribed to it. The do-not-send list holds email addresses, and is not asked.
     *
     * @param  list<MailingList>  $lists  The lists.
     * @return list<Person>
     */
    public function peopleOf(array $lists): array
    {
        $people = [];
        foreach ($this->onLists($lists) as $recipient) {
            if ($recipient->person !== null) {
                $people[$recipient->person->id] ??= $recipient->person;

                continue;
            }
            $address = $this->subscriptions->findAddress($recipient->address);
            foreach ($address === null ? [] : $this->peopleAt($address) as $person) {
                $people[$person->id] ??= $person;
            }
        }

        return array_values($people);
    }

    /**
     * How many addresses a message to one list goes to now.
     *
     * @param  MailingList  $list  The list.
     */
    public function size(MailingList $list): int
    {
        return count($this->of([$list]));
    }

    /**
     * The email address known to be a person's, in lower case, that a list sends to; null where none is.
     *
     * @param  Person  $person  The person.
     */
    public function addressOf(Person $person): ?string
    {
        return $this->addressesOf([$person])[$person->id] ?? null;
    }

    /**
     * The email address known to be each of some people's, in lower case, in as few reads as it can.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, string> By the people's row keys; a person with none is not there.
     */
    public function addressesOf(array $people): array
    {
        $addresses = [];
        $points = $this->people->emailsOf($people);
        // Those whose messages go to an address not known to be theirs have every way to reach them read once for them all.
        $unknown = array_values(array_filter($people, static fn (Person $person): bool => ! (isset($points[$person->id]) && ($points[$person->id]->for_sign_in || $points[$person->id]->confirmed_at !== null))));
        $others = $this->destinations->knownEmailsOf($unknown);
        foreach ($people as $person) {
            $point = $points[$person->id] ?? null;
            $known = $point !== null && ($point->for_sign_in || $point->confirmed_at !== null) ? $point->value : ($others[$person->id] ?? null);
            if ($known !== null) {
                $addresses[$person->id] = mb_strtolower($known);
            }
        }

        return $addresses;
    }

    /**
     * The people on record an address is the known address of, as {@see addressOf()} answers for each.
     *
     * @param  MessageAddress  $address  The address.
     * @return list<Person>
     */
    public function peopleAt(MessageAddress $address): array
    {
        $keys = ContactPoint::query()->where('type', ContactPointType::Email->value)->whereRaw('lower(value) = ?', [$address->address])
            ->distinct()->pluck('person_id')->all();
        if ($keys === []) {
            return [];
        }
        $people = array_values(Person::query()->whereIn('id', $keys)->orderBy('id')->get()->filter(static fn (Person $person): bool => ! $person->isMerged())->all());
        $known = $this->addressesOf($people);

        return array_values(array_filter($people, static fn (Person $person): bool => ($known[$person->id] ?? null) === $address->address));
    }

    /**
     * Whether any of some people is in a computed list's set now.
     *
     * @param  MailingList  $list  A computed list.
     * @param  list<Person>  $people  The people.
     */
    public function anyInSet(MailingList $list, array $people): bool
    {
        $set = $list->peopleSet();
        if ($set === null) {
            return false;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        foreach ($people as $person) {
            if ($this->sets->contains($set, $person, $now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The addresses some lists are sent to now, each once, by address, the do-not-send list not yet asked.
     *
     * @param  list<MailingList>  $lists  The lists.
     * @return array<string, ListRecipient>
     */
    private function onLists(array $lists): array
    {
        $recipients = [];
        foreach ($lists as $list) {
            foreach ($this->onList($list) as $recipient) {
                $recipients[$recipient->address] ??= $recipient;
            }
        }

        return $recipients;
    }

    /**
     * The addresses one list is sent to now, the do-not-send list not yet asked.
     *
     * @param  MailingList  $list  The list.
     * @return list<ListRecipient>
     */
    private function onList(MailingList $list): array
    {
        if ($list->retired_at !== null) {
            return [];
        }
        if ($list->type === MailingListType::Subscribed) {
            return array_map(static fn (MessageAddress $address): ListRecipient => new ListRecipient($address->address, null), $this->subscriptions->subscribedTo($list));
        }
        $set = $list->peopleSet();
        $people = $set === null ? [] : $this->sets->people($set);
        $byAddress = [];
        foreach ($this->addressesOf($people) as $personKey => $address) {
            $byAddress[$address] ??= $personKey;
        }
        $records = $this->subscriptions->findAddresses(array_keys($byAddress));
        $off = [];
        if ($records !== []) {
            $on = $this->subscriptions->notUnsubscribedAmong($list, array_values($records));
            foreach ($records as $address => $record) {
                if (! in_array($record->id, $on, true)) {
                    $off[$address] = true;
                }
            }
        }
        $byKey = [];
        foreach ($people as $person) {
            $byKey[$person->id] = $person;
        }
        $recipients = [];
        foreach ($byAddress as $address => $personKey) {
            if (! isset($off[$address])) {
                $recipients[] = new ListRecipient($address, $byKey[$personKey]);
            }
        }

        return $recipients;
    }
}
