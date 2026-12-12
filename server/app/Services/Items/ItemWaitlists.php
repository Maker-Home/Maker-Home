<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Items\ItemWaitlistEntryEnd;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Items\SendItemWaitlistNotice;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Items\Item;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Items\ItemWaitlistSettings;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * The waitlists of extra items (docs/design.md SVC-10): the one place an entry is made, offered a unit,
 * and ended. An entry makes no holding and no invoice. The units the waitlist asks are free to nobody else
 * ({@see ItemWaitlistReader}); a unit that frees is offered to the first entry with no offer whose person
 * is in good standing, for that entry alone, for the time a setting gives. An offer that runs out is
 * cleared, counted as missed and told, and the unit is offered on; the entry keeps its place. Taking the
 * item ends the entry once the unit is truly taken: at once for a take that charges nothing or that the
 * payer's credit pays, and for one that orders a charge, once that charge has succeeded and paid the take's
 * days. A charge declined or dropped leaves the entry as it stood, its offer standing until it runs out, so
 * its person may pay another way inside it; while the charge is on its way the offer is not passed, even
 * once its time has run. An entry whose take has been paid is ended by the next act
 * under the item's lock: a take of the item by its person, or the pass that offers the item's units, which
 * runs every minute ({@see endTaken()}).
 *
 * Every act here runs under the item's lock, the first lock every path that takes or frees a unit
 * takes, so an offer and a take never pass each other.
 */
final readonly class ItemWaitlists
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ItemWaitlistReader  $reader  Where each entry stands, and the units free.
     * @param  MembershipStatuses  $statuses  Whether a person joining is in good standing.
     * @param  HookAnnouncer  $hooks  Announces a unit offered.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  SettingsReader  $settings  The length of an offer.
     * @param  MembershipDays  $days  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who ended an entry, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ItemWaitlistReader $reader,
        private MembershipStatuses $statuses,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Join an item's waitlist, under its lock. An entry not ended for the person there is answered as it
     * stands. Otherwise: `unknownReference` naming `itemId` for an item not offered, or one only admins
     * give; `itemNotNumbered` for an item with no numbered units; `notInGoodStanding` for a person not
     * in good standing; `itemNotFull` while a unit is free to them.
     *
     * @param  Item  $item  The item.
     * @param  Person  $person  Who joins.
     * @return ItemWaitlistEntry|Refusal The entry, made or standing.
     */
    public function join(Item $item, Person $person): ItemWaitlistEntry|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($item, $person): ItemWaitlistEntry|Refusal {
                $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
                $status = $this->reader->standingOf($locked, $person);
                if ($status !== null) {
                    return $status;
                }
                if (! $locked->offered || $locked->taken_by === ItemTakenBy::AdminsAssign) {
                    return new Refusal(RefusalCode::UnknownReference, 'That service is not offered.', 'The service is not offered now, or only admins give it.', ['itemId' => 'Not a service offered now.']);
                }
                if (! $locked->numbered) {
                    return new Refusal(RefusalCode::ItemNotNumbered, 'This service has no units to wait for. It can be taken at once.', 'The service hands out no numbered units, so it has no waitlist.');
                }
                if ($this->statuses->getStatusNow($person)->status !== MembershipStatus::Good) {
                    return new Refusal(RefusalCode::NotInGoodStanding, 'The waitlist is for members in good standing.', 'The person\'s standing is not good (SVC-1, SVC-10).');
                }
                if ($this->reader->freeFor($locked, null) > 0) {
                    return new Refusal(RefusalCode::ItemNotFull, 'A unit of this service is free now, so it can be taken at once.', 'A unit is neither retired, held nor asked by the waitlist.');
                }
                $entry = new ItemWaitlistEntry([
                    'item_id' => $locked->id,
                    'person_id' => $person->id,
                    'offer_expires_at' => null,
                    'offers_missed' => 0,
                    'ended_at' => null,
                    'ended_as' => null,
                    'ended_by_person_id' => null,
                    'recurring_item_id' => null,
                ]);
                $entry->save();
                $this->log->info('An entry on a service\'s waitlist was made', ['itemWaitlistEntryId' => $entry->public_id, 'itemId' => $locked->public_id]);

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            // Two joins of one person at once: the second answers the entry the first made.
            return ItemWaitlistEntry::query()->where('item_id', $item->id)->where('person_id', $person->id)->whereNull('ended_at')->firstOrFail();
        }
    }

    /**
     * Leave a waitlist, under the item's lock: the entry ends as left. With a live offer this declines
     * the unit, and it is offered on in the same transaction. One ended is answered as it stands.
     *
     * @param  ItemWaitlistEntry  $entry  The entry.
     * @param  ActedBy  $by  Who leaves it, the admin or the integration key that removes it, or nobody on record.
     */
    public function leave(ItemWaitlistEntry $entry, ActedBy $by): ItemWaitlistEntry
    {
        return $this->connections->connection()->transaction(function () use ($entry, $by): ItemWaitlistEntry {
            $item = Item::query()->whereKey($entry->item_id)->lockForUpdate()->firstOrFail();
            $locked = ItemWaitlistEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->ended_at !== null) {
                return $locked;
            }
            $declines = $this->reader->offerLive($locked);
            $this->end($locked, ItemWaitlistEntryEnd::Left, $by, null);
            if ($declines) {
                $this->offer($item);
            }

            return $locked;
        });
    }

    /**
     * What a take of an item by a person meets on its waitlist, inside the take's transaction and under
     * the item's lock, which the take holds: the person's entry not ended there, its row locked, and how
     * many units are free to them. An entry whose earlier take has been paid is ended first, as taken.
     *
     * @param  Item  $item  The item, its row locked.
     * @param  Person  $holder  Who would hold it.
     * @return array{0: ?ItemWaitlistEntry, 1: int} The entry, or null for none; and the units free to them.
     */
    public function forTake(Item $item, Person $holder): array
    {
        $this->endTaken($item, $holder);
        $entry = $this->reader->standingOf($item, $holder, true);

        return [$entry, $this->reader->freeFor($item, $entry)];
    }

    /**
     * How many units of an item are free to a person now, as a take by them would find, read without a
     * lock: for a price shown before the take.
     *
     * @param  Item  $item  The item.
     * @param  Person  $person  Who would hold it.
     */
    public function freeTo(Item $item, Person $person): int
    {
        return $this->reader->freeFor($item, $this->reader->standingOf($item, $person));
    }

    /**
     * The refusal of a take that found no unit free to its holder: `offerRanOut` where the last offer the
     * holder's entry was given ran out, so they know they keep their place; `noUnitFree` otherwise.
     *
     * @param  ?ItemWaitlistEntry  $entry  The holder's entry not ended at the item; null for none.
     */
    public function noUnitFor(?ItemWaitlistEntry $entry): Refusal
    {
        if ($entry !== null && $this->reader->offerRanOut($entry)) {
            return new Refusal(RefusalCode::OfferRanOut, 'The unit offered to you is no longer held for you. You keep your place on the waitlist.', 'The entry\'s last offer ran out, and no unit is free to the holder.');
        }

        return new Refusal(RefusalCode::NoUnitFree, 'Every unit of this service is taken. You can join the waitlist.', 'No unit of the service is neither retired, held nor asked by the waitlist.');
    }

    /**
     * End, as accepted, the entry of a person who took the item, where the unit is taken at once: inside
     * the take's transaction, under the item's lock, for a take that orders no charge. A take that orders
     * one leaves the entry standing until that charge has paid it ({@see endTaken()}).
     *
     * @param  ItemWaitlistEntry  $entry  The entry, its row locked.
     * @param  ActedBy  $by  Who took the item: a person, an integration key that assigned it, or nobody on record.
     * @param  int  $holdingKey  The holding the take opened.
     */
    public function accepted(ItemWaitlistEntry $entry, ActedBy $by, int $holdingKey): void
    {
        if ($entry->ended_at === null) {
            $this->end($entry, ItemWaitlistEntryEnd::Accepted, $by, $holdingKey);
        }
    }

    /**
     * End as left the later of two entries not ended at one item that a merge would leave on one person,
     * so the person kept holds one entry there, the earlier (MEM-14): inside the merge's transaction, before
     * the people move.
     *
     * @param  Person  $from  The person merged away.
     * @param  Person  $to  The person kept.
     */
    public function beforeMerge(Person $from, Person $to): void
    {
        $kept = ItemWaitlistEntry::query()->where('person_id', $to->id)->whereNull('ended_at')->get()->keyBy('item_id');
        foreach (ItemWaitlistEntry::query()->where('person_id', $from->id)->whereNull('ended_at')->orderBy('id')->get() as $entry) {
            $other = $kept->get($entry->item_id);
            if ($other instanceof ItemWaitlistEntry) {
                $this->end($other->id > $entry->id ? $other : $entry, ItemWaitlistEntryEnd::Left, ActedBy::system(), null);
            }
        }
    }

    /**
     * Offer the units free at an item to its waitlist, under its lock (SVC-10). First each entry whose take
     * has been paid is ended, as taken ({@see endTaken()}). Then each offer whose time
     * has passed is cleared, counted as missed and told; its entry keeps its place, and is not offered again
     * in this pass. Then the units neither retired nor held, less the live offers, are offered one each to
     * the entries with no offer, in order of joining, passing over a person not in good standing, each until
     * the offer's length from now. Each offer announces its hook and pushes its notice. An item that is not
     * offered, or has no numbered units, offers nothing.
     *
     * @param  Item  $item  The item, its row locked.
     * @return int How many entries were offered a unit.
     */
    public function offer(Item $item): int
    {
        $this->endTaken($item, null);
        $now = $this->days->now();
        $waiting = ItemWaitlistEntry::query()->where('item_id', $item->id)->whereNull('ended_at')->orderBy('id')->lockForUpdate()->get();
        $passed = [];
        foreach ($waiting as $entry) {
            // An offer whose take's charge is still on its way is not passed: the charge decides it.
            if ($entry->offer_expires_at !== null && $entry->offer_expires_at <= $now && ! $this->takeUnderWay($item, $entry)) {
                $this->clearOffer($entry);
                $passed[$entry->id] = true;
            }
        }
        if (! $item->offered || ! $item->numbered) {
            return 0;
        }
        $free = $this->reader->unheld($item) - $this->reader->offeredUnits($item);
        if ($free <= 0) {
            return 0;
        }
        $candidates = array_values(array_filter($waiting->all(), fn (ItemWaitlistEntry $entry): bool => ! isset($passed[$entry->id]) && ! $this->reader->offerLive($entry)));
        $good = $this->reader->inGoodStanding(array_values(array_unique(array_map(static fn (ItemWaitlistEntry $entry): int => $entry->person_id, $candidates))));
        $until = CarbonImmutable::instance($now)->addSeconds(max(ItemWaitlistSettings::LEAST_OFFER_SECONDS, $this->settings->integer(ItemWaitlistSettings::OFFER_SECONDS)));
        $offered = 0;
        foreach ($candidates as $entry) {
            if ($free <= 0) {
                break;
            }
            if (! isset($good[$entry->person_id])) {
                continue;
            }
            $entry->offer_expires_at = $until;
            $entry->save();
            $free--;
            $offered++;
            $this->hooks->announce(HookName::ItemWaitlistOffered, [
                'itemWaitlistEntryId' => $entry->public_id,
                'itemId' => $item->public_id,
                'personId' => (string) Person::query()->whereKey($entry->person_id)->value('public_id'),
            ]);
            $this->jobs->dispatch(new SendItemWaitlistNotice(ItemWaitlistNotices::OFFERED, $entry->public_id, $until->format('U.u')));
            $this->log->info('A unit was offered from a service\'s waitlist', ['itemWaitlistEntryId' => $entry->public_id, 'itemId' => $item->public_id]);
        }

        return $offered;
    }

    /**
     * Offer, under an item's lock in a transaction of its own, the units free at it: the work of a unit
     * that frees outside any act of the waitlist, such as a unit added.
     *
     * @param  Item  $item  The item.
     * @return int How many entries were offered a unit.
     */
    public function offerAt(Item $item): int
    {
        return $this->connections->connection()->transaction(fn (): int => $this->offer(Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail()));
    }

    /**
     * One run of the job: each item that has entries not ended, each in a transaction of its own under
     * its lock ({@see offer()}).
     *
     * @return int How many items were run.
     */
    public function runAll(): int
    {
        $keys = array_map('intval', ItemWaitlistEntry::query()->whereNull('ended_at')->distinct()->orderBy('item_id')->pluck('item_id')->all());
        $run = 0;
        foreach (Item::query()->whereKey($keys)->orderBy('id')->get() as $item) {
            $this->offerAt($item);
            $run++;
        }

        return $run;
    }

    /**
     * End, as accepted, each entry not ended at an item whose person's take of it has been paid since they
     * joined: a holding of the item they hold, made after the entry, not undone, whose take's charge
     * succeeded and whose days are recorded. Under the item's lock, as every act here. It is ended by who
     * ordered that charge, the admin or the integration key, or the payer where nobody ordered it for them,
     * and names the holding.
     *
     * @param  Item  $item  The item, its row locked.
     * @param  ?Person  $person  Whose entry alone; null for every entry at the item.
     */
    private function endTaken(Item $item, ?Person $person): void
    {
        $entries = ItemWaitlistEntry::query()->where('item_id', $item->id)->whereNull('ended_at')
            ->when($person !== null, static fn (Builder $query): Builder => $query->where('person_id', $person?->id))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($entries as $entry) {
            $taken = RecurringItem::query()->where('item_id', $item->id)->where('holder_person_id', $entry->person_id)->whereNull('undone_at')
                ->where('created_at', '>=', $entry->created_at)
                ->whereExists(static fn (QueryBuilder $paid): QueryBuilder => $paid->selectRaw('1')->from('recurring_item_periods')->whereColumn('recurring_item_periods.recurring_item_id', 'recurring_items.id'))
                ->orderBy('id')->get();
            foreach ($taken as $holding) {
                $charge = Charge::query()->where('origin', PaymentsChargeOrigin::ItemTaken->value)->where('origin_key', RecurringItems::ORIGIN_KEY_PREFIX.$holding->public_id)
                    ->where('state', PaymentsChargeState::Succeeded->value)->first();
                if ($charge !== null) {
                    $this->end($entry, ItemWaitlistEntryEnd::Accepted, $this->orderedBy($charge), $holding->id);

                    break;
                }
            }
        }
    }

    /**
     * Whether an entry's person has a take of the item whose charge is not settled yet: a holding of the
     * item they hold, made after the entry, not undone, whose take's charge is still ordered, being sent or
     * waiting on the payment company. Its offer is then neither passed nor missed while the charge decides
     * it: paid, the entry ends as taken; declined or dropped, the take is undone and the offer, run out,
     * is passed at the next pass.
     *
     * @param  Item  $item  The item, its row locked.
     * @param  ItemWaitlistEntry  $entry  The entry, its row locked.
     */
    private function takeUnderWay(Item $item, ItemWaitlistEntry $entry): bool
    {
        $keys = RecurringItem::query()->where('item_id', $item->id)->where('holder_person_id', $entry->person_id)->whereNull('undone_at')
            ->where('created_at', '>=', $entry->created_at)->pluck('public_id')->all();
        if ($keys === []) {
            return false;
        }

        return Charge::query()->where('origin', PaymentsChargeOrigin::ItemTaken->value)
            ->whereIn('origin_key', array_map(static fn (mixed $id): string => RecurringItems::ORIGIN_KEY_PREFIX.(string) $id, $keys))
            ->whereNotIn('state', [PaymentsChargeState::Succeeded->value, PaymentsChargeState::Failed->value, PaymentsChargeState::Dropped->value])->exists();
    }

    /**
     * Who ordered a take's charge: the admin or the integration key who ordered it for the payer, or the
     * payer, who ordered their own.
     *
     * @param  Charge  $charge  The charge.
     */
    private function orderedBy(Charge $charge): ActedBy
    {
        $key = $charge->ordered_by_integration_key_id === null ? null : IntegrationKey::query()->whereKey($charge->ordered_by_integration_key_id)->first();
        if ($key !== null) {
            return ActedBy::key($key);
        }

        return ActedBy::personOrSystem(Person::query()->whereKey($charge->ordered_by_person_id ?? $charge->person_id)->first());
    }

    /**
     * Clear an offer that ran out, count it as missed and tell the person; the entry keeps its place.
     *
     * @param  ItemWaitlistEntry  $entry  The entry, its row locked.
     */
    private function clearOffer(ItemWaitlistEntry $entry): void
    {
        $until = $entry->offer_expires_at?->format('U.u') ?? '';
        $entry->offer_expires_at = null;
        $entry->offers_missed++;
        $entry->save();
        $this->jobs->dispatch(new SendItemWaitlistNotice(ItemWaitlistNotices::PASSED, $entry->public_id, $until));
        $this->log->info('An offer from a service\'s waitlist ran out', ['itemWaitlistEntryId' => $entry->public_id]);
    }

    /**
     * End an entry once, with how, by whom and the holding it opened; an offer it held goes with it.
     *
     * @param  ItemWaitlistEntry  $entry  The entry, its row locked.
     * @param  ItemWaitlistEntryEnd  $as  How it ends.
     * @param  ActedBy  $by  Who ended it: a person, an integration key, or nobody on record.
     * @param  ?int  $holdingKey  The holding taking the item opened; null for none.
     */
    private function end(ItemWaitlistEntry $entry, ItemWaitlistEntryEnd $as, ActedBy $by, ?int $holdingKey): void
    {
        $entry->ended_at = CarbonImmutable::instance($this->days->now());
        $entry->ended_as = $as;
        $entry->fill($this->keyColumns->columns($by, 'item_waitlist_entries', 'ended'));
        $entry->recurring_item_id = $holdingKey;
        $entry->offer_expires_at = null;
        $entry->save();
        $this->log->info('An entry on a service\'s waitlist ended', ['itemWaitlistEntryId' => $entry->public_id, 'as' => $as->value]);
    }
}
