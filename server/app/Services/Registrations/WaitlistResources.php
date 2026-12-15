<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Registrations\WaitlistEntryState;
use App\Enums\Registrations\WaitlistPurchaseState;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\WaitlistEntry as WaitlistEntryResource;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Purchases\Purchases;
use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\Sessions\SessionRuleSet;

/**
 * The answers of places on waitlists (docs/design.md EVT-31): each with its session's title and where it
 * stands, worked out now; whole, or the first fields alone for a caller nobody signed in who has just
 * joined; with its address and missed offers only for an admin who lists who is registered; and for a
 * place that took its seat by a purchase, where that purchase stands, by the purchases part's own reading.
 */
final readonly class WaitlistResources
{
    /**
     * @param  WaitlistReader  $reader  Where each stands, and its place in line.
     * @param  RegistrationChecks  $checks  Whether each session still takes registrations.
     * @param  SessionRules  $rules  Each session's title.
     * @param  Authorizer  $permissions  Whether a reader lists who is registered for every session.
     * @param  Purchases  $purchases  Where the purchase an accepted place opened stands.
     * @param  PricingLevels  $levels  The pricing level each place waits for.
     */
    public function __construct(
        private WaitlistReader $reader,
        private RegistrationChecks $checks,
        private SessionRules $rules,
        private Authorizer $permissions,
        private Purchases $purchases,
        private PricingLevels $levels,
    ) {}

    /**
     * A place as its read gives it to the caller: whole, with its address and missed offers for one who lists
     * who is registered for every session.
     *
     * @param  SessionWaitlistEntry  $entry  The place.
     * @param  Caller  $caller  Who reads it.
     */
    public function read(SessionWaitlistEntry $entry, Caller $caller): WaitlistEntryResource
    {
        return $this->of([$entry], true, $this->permissions->checkAllRecords($caller, Permission::EventsSessionWaitlistEntryView) === true)[0];
    }

    /**
     * The sessions of a person's places not ended that no longer take registrations, for a list in the
     * state closed.
     *
     * @param  Person  $person  The person.
     * @return list<int> The sessions' row keys.
     */
    public function closedSessionKeysOf(Person $person): array
    {
        $keys = SessionWaitlistEntry::query()->where('person_id', $person->id)->whereNull('ended_at')->distinct()->pluck('session_id')->all();
        $closed = [];
        foreach (Session::query()->whereKey($keys)->get() as $session) {
            if ($this->checks->openRefusal($session) !== null) {
                $closed[] = $session->id;
            }
        }

        return $closed;
    }

    /**
     * The answers for places, in the order given.
     *
     * @param  list<SessionWaitlistEntry>  $entries  The places.
     * @param  bool  $whole  Whether past the first fields: false for a caller nobody signed in who has just joined.
     * @param  bool  $admin  Whether the address and the missed offers are given.
     * @return list<WaitlistEntryResource>
     */
    public function of(array $entries, bool $whole = true, bool $admin = false): array
    {
        if ($entries === []) {
            return [];
        }
        $sessions = Session::query()->whereKey(array_values(array_unique(array_map(static fn (SessionWaitlistEntry $entry): int => $entry->session_id, $entries))))->get()->keyBy('id');
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of(array_values($sessions->all())));
        $open = [];
        foreach ($sessions as $key => $session) {
            $open[$key] = $this->checks->openRefusal($session) === null;
        }
        $people = Person::query()->whereKey(array_values(array_filter(array_map(static fn (SessionWaitlistEntry $entry): ?int => $entry->person_id, $entries))))->get()->keyBy('id');
        // The purchases the places that took their seats opened, read for the page at once.
        $purchaseKeys = $whole ? array_values(array_unique(array_filter(array_map(static fn (SessionWaitlistEntry $entry): ?int => $entry->purchase_id, $entries)))) : [];
        $purchases = $purchaseKeys === [] ? [] : Purchase::query()->whereKey($purchaseKeys)->get()->keyBy('id')->all();
        $positions = $whole ? $this->reader->positionsOf($entries) : [];
        $levels = $this->levels->byKeys(array_values(array_filter(array_map(static fn (SessionWaitlistEntry $entry): ?int => $entry->pricing_level_id, $entries))));

        return array_map(function (SessionWaitlistEntry $entry) use ($sessions, $titles, $open, $people, $whole, $admin, $purchases, $positions, $levels): WaitlistEntryResource {
            $session = $sessions->get($entry->session_id) ?? throw new \LogicException('A place on a waitlist names an event on file.');
            $state = $this->reader->stateOf($entry, $open[$session->id]);
            if (! $whole) {
                return new WaitlistEntryResource($entry->publicId(), Reference::byId($session->publicId(), $titles[$session->id]), $entry->quantity, $state, pricingLevel: isset($levels[(int) $entry->pricing_level_id]) ? Reference::of($levels[(int) $entry->pricing_level_id]) : null);
            }
            $person = $entry->person_id === null ? null : $people->get($entry->person_id);

            return new WaitlistEntryResource(
                $entry->publicId(),
                Reference::byId($session->publicId(), $titles[$session->id]),
                $entry->quantity,
                $state,
                $person instanceof Person ? Reference::of($person) : null,
                $positions[$entry->id] ?? null,
                $this->reader->offerLive($entry) ? $entry->offer_expires_at : null,
                $this->reader->offerLive($entry) && $entry->offer_shared,
                $entry->created_at,
                $entry->ended_at,
                $admin ? $entry->address : null,
                $admin ? $entry->offers_missed : null,
                $state === WaitlistEntryState::Accepted && $entry->purchase_id !== null && isset($purchases[$entry->purchase_id]) ? $this->purchaseState($purchases[$entry->purchase_id]) : null,
                isset($levels[(int) $entry->pricing_level_id]) ? Reference::of($levels[(int) $entry->pricing_level_id]) : null,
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
