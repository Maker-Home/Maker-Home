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
use Illuminate\Database\Eloquent\Builder;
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

        return $list !== null && MailingListBook::takesSignUps($list);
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
     * @param  ?int  $blastId  The row key of the blast whose email carried the link it is made from (MSG-4); null for none.
     * @return bool Whether anything was written: an unsubscribe from one list where the address is sent it
     *              now, and from every list unless that is the address's last act already.
     */
    public function unsubscribe(MessageAddress $address, ?MailingList $list, ListUnsubscribeWay $way, bool $inSet = false, ?int $blastId = null): bool
    {
        return $this->connections->connection()->transaction(function () use ($address, $list, $way, $inSet, $blastId): bool {
            $this->lock($address);
            $changes = $list === null ? ! $this->unsubscribedFromEveryList($address) : $this->isOn($list, $address, $inSet);
            if (! $changes) {
                return false;
            }
            $unsubscribe = new ListUnsubscribe(['message_address_id' => $address->id, 'mailing_list_id' => $list?->id, 'way' => $way, 'blast_id' => $blastId]);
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
        $latest = $this->latestSubscriptions($list, null);
        $off = $this->latestUnsubscribes($list, array_keys($latest));
        $on = array_keys(array_filter($latest, static fn (CarbonImmutable $at, int $addressKey): bool => ! isset($off[$addressKey]) || $at->greaterThan($off[$addressKey]), ARRAY_FILTER_USE_BOTH));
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
     * Of some addresses, the row keys of those a subscribed list is sent to now.
     *
     * @param  MailingList  $list  A subscribed list.
     * @param  list<MessageAddress>  $addresses  The addresses.
     * @return list<int>
     */
    public function subscribedAmong(MailingList $list, array $addresses): array
    {
        $keys = array_map(static fn (MessageAddress $address): int => $address->id, $addresses);
        $latest = $this->latestSubscriptions($list, $keys);
        $off = $this->latestUnsubscribes($list, array_keys($latest));

        return array_keys(array_filter($latest, static fn (CarbonImmutable $at, int $addressKey): bool => ! isset($off[$addressKey]) || $at->greaterThan($off[$addressKey]), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Of some addresses of people in a computed list's set, the row keys of those it is sent to now: each
     * with no unsubscribe covering it, or that chose it again after the last one.
     *
     * @param  MailingList  $list  A computed list.
     * @param  list<MessageAddress>  $addresses  The addresses.
     * @return list<int>
     */
    public function notUnsubscribedAmong(MailingList $list, array $addresses): array
    {
        $keys = array_map(static fn (MessageAddress $address): int => $address->id, $addresses);
        $off = $this->latestUnsubscribes($list, $keys);
        $again = $off === [] ? [] : $this->latestSubscriptions($list, array_keys($off));

        return array_values(array_filter($keys, static fn (int $key): bool => ! isset($off[$key]) || (isset($again[$key]) && $again[$key]->greaterThan($off[$key]))));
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
     * The moment of the last subscription to a list of each address, of some or of all.
     *
     * @param  MailingList  $list  The list.
     * @param  ?list<int>  $addressKeys  The addresses' row keys; null for every address.
     * @return array<int, CarbonImmutable> By the address's row key; one with none is not there.
     */
    private function latestSubscriptions(MailingList $list, ?array $addressKeys): array
    {
        if ($addressKeys === []) {
            return [];
        }
        $query = ListSubscription::query()->where('mailing_list_id', $list->id);
        if ($addressKeys !== null) {
            $query->whereIn('message_address_id', $addressKeys);
        }
        $latest = [];
        foreach ($query->toBase()->select('message_address_id')->selectRaw('max(created_at) as latest')->groupBy('message_address_id')->get() as $row) {
            $latest[(int) $row->message_address_id] = CarbonImmutable::parse((string) $row->latest);
        }

        return $latest;
    }

    /**
     * The moment of the last unsubscribe covering a list, from it or from every list, of each of some addresses.
     *
     * @param  MailingList  $list  The list.
     * @param  list<int>  $addressKeys  The addresses' row keys.
     * @return array<int, CarbonImmutable> By the address's row key; one with none is not there.
     */
    private function latestUnsubscribes(MailingList $list, array $addressKeys): array
    {
        $latest = [];
        foreach (array_chunk($addressKeys, 1000) as $chunk) {
            $rows = ListUnsubscribe::query()->whereIn('message_address_id', $chunk)
                ->where(static function (Builder $query) use ($list): void {
                    $query->where('mailing_list_id', $list->id)->orWhereNull('mailing_list_id');
                })
                ->toBase()->select('message_address_id')->selectRaw('max(created_at) as latest')->groupBy('message_address_id')->get();
            foreach ($rows as $row) {
                $latest[(int) $row->message_address_id] = CarbonImmutable::parse((string) $row->latest);
            }
        }

        return $latest;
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
     * Hold an address's row until the transaction ends, so two acts for it come one after the other.
     *
     * @param  MessageAddress  $address  The address.
     */
    private function lock(MessageAddress $address): void
    {
        MessageAddress::query()->whereKey($address->id)->lockForUpdate()->first();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
