<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\MailingLists\MailingListType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Models\MailingLists\ListUnsubscribe;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * Who is on which mailing list, by address (docs/design.md MSG-3, MSG-5, MSG-11, SEC-14; decision 47 of the
 * plan): the one place an address is recorded, a sign-up is asked for and confirmed, an address is
 * subscribed and unsubscribed, and the one decider of whether an address is sent a list.
 *
 * Everything is kept by the address, in lower case, whoever it belongs to ({@see MessageAddress}). A
 * subscription and an unsubscribe are each an act of the address's owner, kept as written for ever; an
 * unsubscribe names one list or every list. Whether an address is sent a list is worked out from the last
 * of those acts that covers the list: a subscribed list sends to an address whose last such act is a
 * subscription to it, and a computed list to anyone in its set whose address has no unsubscribe covering
 * it, or chose the list again after the last one. So an unsubscribe wins over every list it covers until
 * the owner's own later choice, and nothing an admin or the import does on another list undoes it. Acts
 * are told apart by the moment each was made; two at the very same moment count as unsubscribed.
 *
 * An address is on a subscribed list only once its owner confirmed it from the email a sign-up sends
 * ({@see confirm()}), from a link sent to the address, or signed in with that address known to be theirs.
 * Each change is written in a transaction that holds the address's row, so two acts for one address come
 * one after the other; each subscription and each unsubscribe that changes what the address is sent is
 * announced, and one that would change nothing is not written.
 */
final readonly class ListSubscriptions
{
    /** How a moment is handed to a query: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The one rule of who is sent a list at a moment: of the addresses in `:universe`, each with the moment of
     * its last subscription to the list made by then (null for none), those with no unsubscribe covering the
     * list, from it or from every list, made at that moment or after it and by then; with no subscription,
     * any such unsubscribe made by then counts. Its last binding is the moment, after the universe's own.
     */
    private const string STANDING_AT = <<<'SQL'
        SELECT standing.mailing_list_id, standing.message_address_id
        FROM (:universe) standing
        WHERE NOT EXISTS (
            SELECT 1 FROM list_unsubscribes gone
            WHERE gone.message_address_id = standing.message_address_id
            AND (gone.mailing_list_id = standing.mailing_list_id OR gone.mailing_list_id IS NULL)
            AND gone.created_at >= coalesce(standing.subscribed_at, '-infinity') AND gone.created_at <= ?
        )
        ORDER BY standing.mailing_list_id, standing.message_address_id
        SQL;

    /**
     * The universe of {@see STANDING_AT} for subscribed lists: each address's last subscription to a list
     * made by then, of every address or of those in `:among`. Its bindings, in order: the lists' row keys in
     * place of `:lists`, the moment, then the addresses' row keys as one array where `:among` asks them.
     */
    private const string SUBSCRIBERS = <<<'SQL'
        SELECT mailing_list_id, message_address_id, max(created_at) AS subscribed_at
        FROM list_subscriptions
        WHERE mailing_list_id IN (:lists) AND created_at <= ? :among
        GROUP BY mailing_list_id, message_address_id
        SQL;

    /** How {@see SUBSCRIBERS} is kept to some addresses: their row keys as one array. */
    private const string AMONG = 'AND message_address_id = ANY(CAST(? AS bigint[]))';

    /**
     * The universe of {@see STANDING_AT} for computed lists: each of some pairs of a list and an address,
     * with the address's last subscription to that list made by then, or none. Its bindings, in order: the
     * moment, then the lists' row keys and the addresses' row keys, each as one array, paired in order.
     */
    private const string IN_SET = <<<'SQL'
        SELECT asked.list_id AS mailing_list_id, asked.id AS message_address_id,
            (SELECT max(made.created_at) FROM list_subscriptions made
                WHERE made.mailing_list_id = asked.list_id AND made.message_address_id = asked.id AND made.created_at <= ?) AS subscribed_at
        FROM unnest(CAST(? AS bigint[]), CAST(? AS bigint[])) AS asked(list_id, id)
        SQL;

    /**
     * How many addresses each of some subscribed lists is sent to now by {@see STANDING_AT}, an address on
     * the do-not-send list (MSG-6) left out, grouped by list. Its bindings are those of the rule over
     * {@see SUBSCRIBERS} of every address.
     */
    private const string SENT_COUNTS = <<<'SQL'
        SELECT sent.mailing_list_id, count(*) AS size
        FROM (:standing) sent
        JOIN message_addresses addresses ON addresses.id = sent.message_address_id
        WHERE NOT EXISTS (SELECT 1 FROM do_not_send_addresses listed WHERE lower(listed.address) = lower(addresses.address))
        GROUP BY sent.mailing_list_id
        SQL;

    /**
     * What changed on some lists between two moments: the addresses that subscribed, and the unsubscribes
     * covering a list made by an address on it just before, one with a subscription to it before the
     * unsubscribe and no unsubscribe covering it between the two. Its bindings, in order: the first and
     * the last moment twice, then the lists' row keys in place of `:lists`.
     */
    private const string CHANGES_BETWEEN = <<<'SQL'
        SELECT lists.id,
            (SELECT count(DISTINCT joined.message_address_id) FROM list_subscriptions joined
                WHERE joined.mailing_list_id = lists.id AND joined.created_at >= ? AND joined.created_at <= ?) AS subscribed,
            (SELECT count(*) FROM list_unsubscribes gone
                WHERE (gone.mailing_list_id = lists.id OR gone.mailing_list_id IS NULL) AND gone.created_at >= ? AND gone.created_at <= ?
                AND EXISTS (
                    SELECT 1 FROM list_subscriptions was
                    WHERE was.mailing_list_id = lists.id AND was.message_address_id = gone.message_address_id AND was.created_at < gone.created_at
                    AND NOT EXISTS (
                        SELECT 1 FROM list_unsubscribes earlier
                        WHERE earlier.message_address_id = gone.message_address_id
                        AND (earlier.mailing_list_id = lists.id OR earlier.mailing_list_id IS NULL)
                        AND earlier.created_at >= was.created_at AND earlier.created_at < gone.created_at
                    )
                )) AS unsubscribed
        FROM mailing_lists lists
        WHERE lists.id IN (:lists)
        SQL;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every write runs in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  When a request runs out.
     * @param  HookAnnouncer  $hooks  Announces each subscription and unsubscribe.
     * @param  SettingsReader  $settings  How long a sign-up's link lives.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private HookAnnouncer $hooks,
        private SettingsReader $settings,
    ) {}

    /**
     * The record of an address, made the first time it is needed, in a transaction joined to the caller's.
     *
     * @param  string  $address  The address, in any case.
     *
     * @throws \LogicException When an address made at the same moment cannot be read back.
     */
    public function address(string $address): MessageAddress
    {
        $lower = mb_strtolower($address);
        $found = $this->findAddress($lower);
        if ($found !== null) {
            return $found;
        }
        try {
            return $this->connections->connection()->transaction(static function () use ($lower): MessageAddress {
                $made = new MessageAddress(['address' => $lower]);
                $made->save();

                return $made;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->findAddress($lower) ?? throw new \LogicException('An address recorded at the same moment is not found.');
        }
    }

    /**
     * The record of an address, in any case; null where none was made.
     *
     * @param  string  $address  The address.
     */
    public function findAddress(string $address): ?MessageAddress
    {
        return MessageAddress::query()->where('address', mb_strtolower($address))->first();
    }

    /**
     * The records of some addresses, in one read.
     *
     * @param  list<string>  $addresses  The addresses, in any case.
     * @return array<string, MessageAddress> By the address in lower case; one with no record is not there.
     */
    public function findAddresses(array $addresses): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_map(mb_strtolower(...), $addresses))), 1000) as $chunk) {
            foreach (MessageAddress::query()->whereIn('address', $chunk)->get() as $record) {
                $found[$record->address] = $record;
            }
        }

        return $found;
    }

    /**
     * The record of an address by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function findAddressById(string $publicId): ?MessageAddress
    {
        return MessageAddress::query()->where('public_id', $publicId)->first();
    }

    /**
     * A request to join a list by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function findRequest(string $publicId): ?ListSubscriptionRequest
    {
        return ListSubscriptionRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The list a subscription is to.
     *
     * @param  ListSubscription  $subscription  The subscription.
     */
    public function listOf(ListSubscription $subscription): MailingList
    {
        return MailingList::query()->whereKey($subscription->mailing_list_id)->firstOrFail();
    }

    /**
     * Ask to join a list from an address: the request its owner confirms, which is the one already waiting
     * for that list and address where one is, so asking again makes no second request. A request lives as
     * long as the link that confirms it.
     *
     * @param  MailingList  $list  The list, a subscribed one.
     * @param  MessageAddress  $address  The address.
     */
    public function request(MailingList $list, MessageAddress $address): ListSubscriptionRequest
    {
        return $this->connections->connection()->transaction(function () use ($list, $address): ListSubscriptionRequest {
            $this->lock($address);
            $waiting = ListSubscriptionRequest::query()->where('mailing_list_id', $list->id)->where('message_address_id', $address->id)
                ->whereNull('confirmed_at')->where('expires_at', '>', $this->now())->orderByDesc('id')->first();
            if ($waiting !== null) {
                return $waiting;
            }
            $request = new ListSubscriptionRequest([
                'mailing_list_id' => $list->id,
                'message_address_id' => $address->id,
                'expires_at' => $this->now()->addSeconds($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::ConfirmSubscription))),
                'confirmed_at' => null,
            ]);
            $request->save();

            return $request;
        });
    }

    /**
     * Whether a request still waits to be confirmed: it was not confirmed, it has not run out, and its list
     * still takes sign-ups from the public.
     *
     * @param  ListSubscriptionRequest  $request  The request.
     */
    public function stands(ListSubscriptionRequest $request): bool
    {
        if ($request->confirmed_at !== null || ! $request->expires_at->greaterThan($this->now())) {
            return false;
        }
        $list = MailingList::query()->whereKey($request->mailing_list_id)->first();

        return $list !== null && MailingListRepository::takesSignUps($list);
    }

    /**
     * Confirm a request, its owner's own act: the address is subscribed to the list from now on, whatever
     * unsubscribe it had before. A request confirmed already is answered with the subscription it made.
     *
     * @param  ListSubscriptionRequest  $request  The request.
     * @return ListSubscription|Refusal A refusal with code `notFound` for a request that ran out, or whose
     *                                  list no longer takes sign-ups.
     */
    public function confirm(ListSubscriptionRequest $request): ListSubscription|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request): ListSubscription|Refusal {
            $address = MessageAddress::query()->whereKey($request->message_address_id)->firstOrFail();
            $this->lock($address);
            $locked = ListSubscriptionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->confirmed_at !== null) {
                return ListSubscription::query()->where('list_subscription_request_id', $locked->id)->firstOrFail();
            }
            if (! $this->stands($locked)) {
                return StandardRefusals::notFound();
            }
            $locked->confirmed_at = $this->now();
            $locked->save();
            $list = MailingList::query()->whereKey($locked->mailing_list_id)->firstOrFail();

            return $this->write($list, $address, ListSubscriptionWay::Confirmed, $locked);
        });
    }

    /**
     * Subscribe an address to a list, its owner's own act, where it is not sent the list now.
     *
     * @param  MailingList  $list  The list.
     * @param  MessageAddress  $address  The address.
     * @param  ListSubscriptionWay  $way  How the owner chose it, not by a sign-up's email.
     * @param  bool  $inSet  For a computed list, whether a person the address is for is in its set now.
     * @return bool Whether it changed what the address is sent.
     */
    public function subscribe(MailingList $list, MessageAddress $address, ListSubscriptionWay $way, bool $inSet = false): bool
    {
        return $this->connections->connection()->transaction(function () use ($list, $address, $way, $inSet): bool {
            $this->lock($address);
            if ($this->isOn($list, $address, $inSet) || ($list->type === MailingListType::Computed && ! $inSet)) {
                return false;
            }
            $this->write($list, $address, $way, null);

            return true;
        });
    }

    /**
     * Unsubscribe an address, from one list or from every list, kept for ever.
     *
     * @param  MessageAddress  $address  The address.
     * @param  ?MailingList  $list  The list; null for every list.
     * @param  ListUnsubscribeWay  $way  How.
     * @param  bool  $inSet  For a computed list, whether a person the address is for is in its set now.
     * @param  ?int  $broadcastId  The row key of the broadcast whose email carried the link it is made from (MSG-4); null for none.
     * @return bool Whether anything was written: an unsubscribe from one list where the address is sent it
     *              now, and from every list unless that is the address's last act already.
     */
    public function unsubscribe(MessageAddress $address, ?MailingList $list, ListUnsubscribeWay $way, bool $inSet = false, ?int $broadcastId = null): bool
    {
        return $this->connections->connection()->transaction(function () use ($address, $list, $way, $inSet, $broadcastId): bool {
            $this->lock($address);
            $changes = $list === null ? ! $this->unsubscribedFromEveryList($address) : $this->isOn($list, $address, $inSet);
            if (! $changes) {
                return false;
            }
            $unsubscribe = new ListUnsubscribe(['message_address_id' => $address->id, 'mailing_list_id' => $list?->id, 'way' => $way, 'broadcast_id' => $broadcastId]);
            $unsubscribe->save();
            $this->hooks->announce(HookName::MailingListUnsubscribed, ['mailingListId' => $list?->public_id, 'messageAddressId' => $address->public_id, 'listUnsubscribeId' => $unsubscribe->public_id]);

            return true;
        });
    }

    /**
     * Whether an address's last act is an unsubscribe from every list: one was made, and no subscription
     * was made after it.
     *
     * @param  MessageAddress  $address  The address.
     */
    public function unsubscribedFromEveryList(MessageAddress $address): bool
    {
        $everyList = ListUnsubscribe::query()->where('message_address_id', $address->id)->whereNull('mailing_list_id')->max('created_at');
        if ($everyList === null) {
            return false;
        }
        $after = ListSubscription::query()->where('message_address_id', $address->id)->where('created_at', '>', $everyList)->exists();

        return ! $after;
    }

    /**
     * Whether an address is sent a list now: the one decider.
     *
     * @param  MailingList  $list  The list.
     * @param  MessageAddress  $address  The address.
     * @param  bool  $inSet  For a computed list, whether a person the address is for is in its set now.
     */
    public function isOn(MailingList $list, MessageAddress $address, bool $inSet = false): bool
    {
        if ($list->retired_at !== null) {
            return false;
        }
        $on = $list->type === MailingListType::Subscribed
            ? $this->subscribedAmong($list, [$address])
            : ($inSet ? $this->notUnsubscribedAmong($list, [$address]) : []);

        return in_array($address->id, $on, true);
    }

    /**
     * The addresses a subscribed list is sent to now: each whose last act covering it is a subscription to it.
     *
     * @param  MailingList  $list  A subscribed list.
     * @return list<MessageAddress> The first subscribed first.
     */
    public function subscribedTo(MailingList $list): array
    {
        if ($list->retired_at !== null) {
            return [];
        }
        $on = $this->subscribedAt($this->now(), [$list])[$list->id] ?? [];
        if ($on === []) {
            return [];
        }
        $addresses = [];
        foreach (array_chunk($on, 1000) as $chunk) {
            foreach (MessageAddress::query()->whereIn('id', $chunk)->orderBy('id')->get() as $address) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    /**
     * The addresses each of some subscribed lists was sent to at a moment, by the one rule of this class:
     * each whose last act made by then that covers the list, a subscription to it or an unsubscribe from it
     * or from every list, is a subscription to it, an unsubscribe at the very same moment winning. Read in
     * one statement however many lists are asked. A list retired by the moment is sent to nobody.
     *
     * @param  \DateTimeInterface  $at  The moment.
     * @param  list<MailingList>  $lists  Subscribed lists.
     * @return array<int, list<int>> By each list's row key, the row keys of the addresses it was sent to, the
     *                               lowest first; every list asked is there, one sent to nobody with none.
     */
    public function subscribedAt(\DateTimeInterface $at, array $lists): array
    {
        $on = [];
        $asked = [];
        foreach ($lists as $list) {
            $on[$list->id] = [];
            if ($list->retired_at === null || $list->retired_at->greaterThan($at)) {
                $asked[] = $list->id;
            }
        }
        if ($asked === []) {
            return $on;
        }
        foreach ($this->subscribersAt($at, $asked, null) as $listKey => $addressKeys) {
            $on[$listKey] = $addressKeys;
        }

        return $on;
    }

    /**
     * What changed on each of some subscribed lists between two moments, both counted, in one statement
     * however many lists are asked: the addresses that subscribed to it, and the unsubscribes covering it,
     * from it or from every list, each made by an address the list was sent to just before, so an
     * unsubscribe from every list counts on each list it took the address off and on no other.
     *
     * @param  \DateTimeInterface  $from  The first moment.
     * @param  \DateTimeInterface  $to  The last moment.
     * @param  list<MailingList>  $lists  Subscribed lists.
     * @return array<int, array{subscribed: int, unsubscribed: int}> By each list's row key; every list asked is there.
     */
    public function changesBetween(\DateTimeInterface $from, \DateTimeInterface $to, array $lists): array
    {
        $changes = [];
        foreach ($lists as $list) {
            $changes[$list->id] = ['subscribed' => 0, 'unsubscribed' => 0];
        }
        if ($changes === []) {
            return $changes;
        }
        $first = self::stamp($from);
        $last = self::stamp($to);
        $sql = str_replace(':lists', implode(', ', array_fill(0, count($changes), '?')), self::CHANGES_BETWEEN);
        foreach ($this->connections->connection()->select($sql, [$first, $last, $first, $last, ...array_keys($changes)]) as $row) {
            /** @var object{id: int|string, subscribed: int|string, unsubscribed: int|string} $row */
            $changes[(int) $row->id] = ['subscribed' => (int) $row->subscribed, 'unsubscribed' => (int) $row->unsubscribed];
        }

        return $changes;
    }

    /**
     * Of some addresses, the row keys of those a subscribed list is sent to now, by the rule {@see subscribedAt()}
     * asks, kept to those addresses, in one statement however many they are.
     *
     * @param  MailingList  $list  A subscribed list.
     * @param  list<MessageAddress>  $addresses  The addresses.
     * @return list<int> The lowest first.
     */
    public function subscribedAmong(MailingList $list, array $addresses): array
    {
        if ($addresses === []) {
            return [];
        }

        return $this->subscribersAt($this->now(), [$list->id], self::keysOf($addresses))[$list->id] ?? [];
    }

    /**
     * Of some addresses of people in a computed list's set, the row keys of those it is sent to now: by the
     * rule {@see subscribedAt()} asks, each with no unsubscribe covering it, or that chose it again after the
     * last one, in one statement however many they are.
     *
     * @param  MailingList  $list  A computed list.
     * @param  list<MessageAddress>  $addresses  The addresses.
     * @return list<int> In the order the addresses were given.
     */
    public function notUnsubscribedAmong(MailingList $list, array $addresses): array
    {
        return $this->notUnsubscribedAmongEach([$list->id => $addresses])[$list->id];
    }

    /**
     * Of the addresses of people in each of some computed lists' sets, the row keys of those each list is
     * sent to now, by the rule {@see notUnsubscribedAmong()} asks, in one statement however many lists
     * and addresses are asked.
     *
     * @param  array<int, list<MessageAddress>>  $addressesByList  By each computed list's row key, the addresses.
     * @return array<int, list<int>> By each list's row key, in the order its addresses were given; every list asked is there.
     */
    public function notUnsubscribedAmongEach(array $addressesByList): array
    {
        $listKeys = [];
        $addressKeys = [];
        foreach ($addressesByList as $listKey => $addresses) {
            foreach (self::keysOf($addresses) as $key) {
                $listKeys[] = $listKey;
                $addressKeys[] = $key;
            }
        }
        $on = [];
        if ($addressKeys !== []) {
            $moment = self::stamp($this->now());
            foreach ($this->standing(self::IN_SET, [$moment, self::keyArray($listKeys), self::keyArray($addressKeys)], $moment) as $row) {
                $on[(int) $row->mailing_list_id][(int) $row->message_address_id] = true;
            }
        }
        $kept = [];
        foreach ($addressesByList as $listKey => $addresses) {
            $kept[$listKey] = array_values(array_filter(self::keysOf($addresses), static fn (int $key): bool => isset($on[$listKey][$key])));
        }

        return $kept;
    }

    /**
     * How many addresses each of some subscribed lists is sent to now, by the rule {@see subscribedAt()}
     * asks, an address on the do-not-send list left out, as {@see MailingListRecipients::of()} leaves it
     * out: one grouped count, in one statement however many lists are asked. A retired list is sent to
     * nobody.
     *
     * @param  list<MailingList>  $lists  Subscribed lists.
     * @return array<int, int> By each list's row key; every list asked is there.
     */
    public function sentCounts(array $lists): array
    {
        $counts = [];
        $asked = [];
        foreach ($lists as $list) {
            $counts[$list->id] = 0;
            if ($list->retired_at === null) {
                $asked[] = $list->id;
            }
        }
        if ($asked === []) {
            return $counts;
        }
        $moment = self::stamp($this->now());
        $standing = str_replace(
            ':universe',
            str_replace([':lists', ':among'], [implode(', ', array_fill(0, count($asked), '?')), ''], self::SUBSCRIBERS),
            self::STANDING_AT,
        );
        $sql = str_replace(':standing', $standing, self::SENT_COUNTS);
        foreach ($this->connections->connection()->select($sql, [...$asked, $moment, $moment]) as $row) {
            /** @var object{mailing_list_id: int|string, size: int|string} $row */
            $counts[(int) $row->mailing_list_id] = (int) $row->size;
        }

        return $counts;
    }

    /**
     * Whether an address has made any act about a list: a subscription to it, or an unsubscribe from it alone.
     *
     * @param  MailingList  $list  The list.
     * @param  MessageAddress  $address  The address.
     */
    public function hasActedOn(MailingList $list, MessageAddress $address): bool
    {
        return ListSubscription::query()->where('message_address_id', $address->id)->where('mailing_list_id', $list->id)->exists()
            || ListUnsubscribe::query()->where('message_address_id', $address->id)->where('mailing_list_id', $list->id)->exists();
    }

    /**
     * The addresses each of some subscribed lists is sent to at a moment by the one rule, of every address or
     * of some; retirement is the caller's to ask.
     *
     * @param  \DateTimeInterface  $at  The moment.
     * @param  list<int>  $listKeys  The lists' row keys, at least one.
     * @param  ?list<int>  $addressKeys  The addresses' row keys; null for every address.
     * @return array<int, list<int>> By the list's row key, the addresses' row keys, the lowest first; a list sent to nobody is not there.
     */
    private function subscribersAt(\DateTimeInterface $at, array $listKeys, ?array $addressKeys): array
    {
        $moment = self::stamp($at);
        $universe = str_replace(
            [':lists', ':among'],
            [implode(', ', array_fill(0, count($listKeys), '?')), $addressKeys === null ? '' : self::AMONG],
            self::SUBSCRIBERS,
        );
        $bindings = [...$listKeys, $moment, ...($addressKeys === null ? [] : [self::keyArray($addressKeys)])];
        $on = [];
        foreach ($this->standing($universe, $bindings, $moment) as $row) {
            $on[(int) $row->mailing_list_id][] = (int) $row->message_address_id;
        }

        return $on;
    }

    /**
     * Ask the one rule, {@see STANDING_AT}, of a universe of addresses.
     *
     * @param  string  $universe  The universe's statement.
     * @param  list<int|string>  $bindings  The universe's bindings.
     * @param  string  $moment  The moment, stamped.
     * @return list<object{mailing_list_id: int|string, message_address_id: int|string}>
     */
    private function standing(string $universe, array $bindings, string $moment): array
    {
        /** @var list<object{mailing_list_id: int|string, message_address_id: int|string}> */
        return $this->connections->connection()->select(str_replace(':universe', $universe, self::STANDING_AT), [...$bindings, $moment]);
    }

    /**
     * The row keys of some addresses.
     *
     * @param  list<MessageAddress>  $addresses  The addresses.
     * @return list<int>
     */
    private static function keysOf(array $addresses): array
    {
        return array_map(static fn (MessageAddress $address): int => $address->id, $addresses);
    }

    /**
     * Row keys as one array a query is given.
     *
     * @param  list<int>  $keys  The row keys.
     */
    private static function keyArray(array $keys): string
    {
        return '{'.implode(',', $keys).'}';
    }

    /**
     * Write a subscription and announce it.
     *
     * @param  MailingList  $list  The list.
     * @param  MessageAddress  $address  The address, locked.
     * @param  ListSubscriptionWay  $way  How.
     * @param  ?ListSubscriptionRequest  $request  The request it confirms; null for any other way.
     */
    private function write(MailingList $list, MessageAddress $address, ListSubscriptionWay $way, ?ListSubscriptionRequest $request): ListSubscription
    {
        $subscription = new ListSubscription([
            'mailing_list_id' => $list->id,
            'message_address_id' => $address->id,
            'way' => $way,
            'list_subscription_request_id' => $request?->id,
        ]);
        $subscription->save();
        $this->hooks->announce(HookName::MailingListSubscribed, ['mailingListId' => $list->public_id, 'messageAddressId' => $address->public_id, 'listSubscriptionId' => $subscription->public_id]);

        return $subscription;
    }

    /**
     * Hold an address's row until the transaction ends, so two acts for it come one after the other, the
     * check of a change's `If-Match` among them.
     *
     * @param  MessageAddress  $address  The address.
     */
    public function lock(MessageAddress $address): void
    {
        MessageAddress::query()->whereKey($address->id)->lockForUpdate()->first();
    }

    /**
     * A moment as a query is given it, in UTC, so the connection's time zone cannot shift it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function stamp(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
