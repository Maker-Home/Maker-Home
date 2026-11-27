<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Registrations\WaitlistEntryState;
use App\Enums\Registrations\WaitlistPurchaseState;
use App\Http\Resources\Events\PricingLevelSummary;
use App\Http\Resources\Registrations\WaitlistEntry as WaitlistEntryAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Events\EventRules;
use App\Services\Events\PricingLevels;
use App\Services\Purchases\Purchases;
use App\Support\Api\Caller;
use App\Support\Events\EventRuleSet;

/**
 * The answers of places on waitlists (docs/design.md EVT-31): each with its event's title and where it
 * stands, worked out now; whole, or the first fields alone for a caller nobody signed in who has just
 * joined; with its address and missed offers only for an admin who lists who is registered; and for a
 * place that took its seat by a purchase, where that purchase stands, by the purchases part's own reading.
 */
final readonly class WaitlistAnswers
{
    /**
     * @param  WaitlistReader  $reader  Where each stands, and its place in line.
     * @param  RegistrationChecks  $checks  Whether each event still takes registrations.
     * @param  EventRules  $rules  Each event's title.
     * @param  PermissionAnswer  $permissions  Whether a reader lists who is registered for every event.
     * @param  Purchases  $purchases  Where the purchase an accepted place opened stands.
     * @param  PricingLevels  $levels  The pricing level each place waits for.
     */
    public function __construct(
        private WaitlistReader $reader,
        private RegistrationChecks $checks,
        private EventRules $rules,
        private PermissionAnswer $permissions,
        private Purchases $purchases,
        private PricingLevels $levels,
    ) {}

    /**
     * A place as its read gives it to the caller: whole, with its address and missed offers for one who lists
     * who is registered for every event.
     *
     * @param  EventWaitlistEntry  $entry  The place.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(EventWaitlistEntry $entry, Caller $caller): WaitlistEntryAnswer
    {
        return $this->of([$entry], true, $this->permissions->holdsForEveryRecord($caller, Permission::EventsEventWaitlistEntryView) === true)[0];
    }

    /**
     * The events of a person's places not ended that no longer take registrations, for a list in the
     * state closed.
     *
     * @param  Person  $person  The person.
     * @return list<int> The events' row keys.
     */
    public function closedEventKeysOf(Person $person): array
    {
        $keys = EventWaitlistEntry::query()->where('person_id', $person->id)->whereNull('ended_at')->distinct()->pluck('event_id')->all();
        $closed = [];
        foreach (Event::query()->whereKey($keys)->get() as $event) {
            if ($this->checks->openRefusal($event) !== null) {
                $closed[] = $event->id;
            }
        }

        return $closed;
    }

    /**
     * The answers for places, in the order given.
     *
     * @param  list<EventWaitlistEntry>  $entries  The places.
     * @param  bool  $whole  Whether past the first fields: false for a caller nobody signed in who has just joined.
     * @param  bool  $admin  Whether the address and the missed offers are given.
     * @return list<WaitlistEntryAnswer>
     */
    public function of(array $entries, bool $whole = true, bool $admin = false): array
    {
        if ($entries === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (EventWaitlistEntry $entry): int => $entry->event_id, $entries))))->get()->keyBy('id');
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of(array_values($events->all())));
        $open = [];
        foreach ($events as $key => $event) {
            $open[$key] = $this->checks->openRefusal($event) === null;
        }
        $people = Person::query()->whereKey(array_values(array_filter(array_map(static fn (EventWaitlistEntry $entry): ?int => $entry->person_id, $entries))))->get()->keyBy('id');
        // The purchases the places that took their seats opened, read for the page at once.
        $purchaseKeys = $whole ? array_values(array_unique(array_filter(array_map(static fn (EventWaitlistEntry $entry): ?int => $entry->purchase_id, $entries)))) : [];
        $purchases = $purchaseKeys === [] ? [] : Purchase::query()->whereKey($purchaseKeys)->get()->keyBy('id')->all();
        $positions = $whole ? $this->reader->positionsOf($entries) : [];
        $levels = $this->levels->byKeys(array_values(array_filter(array_map(static fn (EventWaitlistEntry $entry): ?int => $entry->pricing_level_id, $entries))));

        return array_map(function (EventWaitlistEntry $entry) use ($events, $titles, $open, $people, $whole, $admin, $purchases, $positions, $levels): WaitlistEntryAnswer {
            $event = $events->get($entry->event_id) ?? throw new \LogicException('A place on a waitlist names an event on file.');
            $state = $this->reader->stateOf($entry, $open[$event->id]);
            if (! $whole) {
                return new WaitlistEntryAnswer($entry->publicId(), $event->publicId(), $titles[$event->id], $entry->quantity, $state, pricingLevel: isset($levels[(int) $entry->pricing_level_id]) ? PricingLevelSummary::of($levels[(int) $entry->pricing_level_id]) : null);
            }
            $person = $entry->person_id === null ? null : $people->get($entry->person_id);

            return new WaitlistEntryAnswer(
                $entry->publicId(),
                $event->publicId(),
                $titles[$event->id],
                $entry->quantity,
                $state,
                $person instanceof Person ? PersonSummary::of($person) : null,
                $positions[$entry->id] ?? null,
                $this->reader->offerLive($entry) ? $entry->offer_expires_at : null,
                $this->reader->offerLive($entry) && $entry->offer_shared,
                $entry->created_at,
                $entry->ended_at,
                $admin ? $entry->address : null,
                $admin ? $entry->offers_missed : null,
                $state === WaitlistEntryState::Accepted && $entry->purchase_id !== null && isset($purchases[$entry->purchase_id]) ? $this->purchaseState($purchases[$entry->purchase_id]) : null,
                isset($levels[(int) $entry->pricing_level_id]) ? PricingLevelSummary::of($levels[(int) $entry->pricing_level_id]) : null,
            );
        }, $entries);
    }

    /**
     * Where the purchase an accepted place opened stands, as the place gives it: paid once it completed,
     * open while it may still be paid, and ended without the seat where its time ran out, it was canceled,
     * or what it bought could not be given.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private function purchaseState(Purchase $purchase): WaitlistPurchaseState
    {
        return match ($this->purchases->stateOf($purchase)) {
            PurchaseState::Completed => WaitlistPurchaseState::Paid,
            PurchaseState::Open => WaitlistPurchaseState::Open,
            PurchaseState::Expired, PurchaseState::Canceled, PurchaseState::Unfulfilled => WaitlistPurchaseState::EndedUnpaid,
        };
    }
}
