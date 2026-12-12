<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventPriceFor;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Jobs\NoShows\SendBlockedRegistrationNotice;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventPurchaseSeat;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Events\AgeLineCheck;
use App\Services\Events\EventRepository;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Services\RateLimits\AfterTransactions;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Events\GuestRule;
use App\Support\Events\PricingLevelDetails;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;
use App\Support\Registrations\EventPurchaseDetails;
use App\Support\Registrations\RegistrationRefused;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\TypedAttendee;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Log\LoggerInterface;

/**
 * Seats at an event bought as a purchase (docs/design.md EVT-4, EVT-6, SEC-13, R419, R524): by a nonmember
 * who types who they are, by a parent who registers a child, and by a member paying with a card that is
 * not saved. Opening one makes no person, no registration and no invoice: it holds the seats while it is
 * open, and completing it, by its charge or with nothing to pay, places it through
 * {@see EventPurchaseType}.
 *
 * Opening locks the event's row, so of two buyers wanting its last seat one holds it and the other is
 * refused before anything is made. The address a buyer nobody signed in types is looked up once, for a
 * block from registering (EVT-4, EVT-21): an address on file for a person a block holds for is refused in
 * words that give no reason, and an email to that address says why and until when. Every other answer is
 * the same whatever is on file (SEC-16, D214).
 *
 * A person let in at the door opens one with an event walk-in code (EVT-40), for themselves where they
 * attend and the people they register with them, as any purchase seats them, and never a guest: under
 * the event's lock, once the caller's earlier purchases there are let go, the code must still be open, and
 * the checks are asked with what it lifts. The bounds on the seats and free seats of one address (SEC-13)
 * are not asked of it, since everyone at the door comes from one address and the code is the bound. The
 * purchase names its code, and runs out or fails as any does, leaving the code open again for what is
 * left of its time.
 */
final readonly class EventPurchases
{
    /** Whether a purchase of seats saves the card entered: it never does, since a seat is paid once. */
    public const bool SAVES_METHOD = false;

    /** The most characters of an event's title a line repeats. */
    private const int TITLE_LENGTH = 150;

    /** Why a guest is refused with an event walk-in code, as both ways of registering say it. */
    public const string WALK_IN_NO_GUEST = 'An event walk-in code seats the person and the people registered with them, so no guest comes with it.';

    /** How far back the free seats one address was given at one event are counted, in seconds: a day. */
    private const int FREE_SEATS_SPAN_SECONDS = 86_400;

    /** How far back the holds one address let lapse at one event are counted, in seconds: a day. */
    private const int LAPSED_SPAN_SECONDS = 86_400;

    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a purchase is opened in. Its default connection is asked at each call.
     * @param  RegistrationChecks  $checks  The checks of registering, and the price each person pays.
     * @param  EventRepository  $events  An event's rules.
     * @param  AgeLineCheck  $ageLines  Whether an event asks a person's age.
     * @param  PersonAges  $ages  Whether a buyer is an adult, to be a guardian.
     * @param  Purchases  $purchases  Opens the purchase, and what stands open.
     * @param  LedgerReader  $ledger  The organization's currency.
     * @param  SettingsReader  $settings  How long a seat is held, and the free seats for one address.
     * @param  MembershipDays  $days  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  WaitlistReader  $waitlist  The offer a buyer holds.
     * @param  Waitlists  $waitlists  Ends the place whose offered seat a purchase takes.
     * @param  WaitlistOpenings  $openings  Whether a seat open is for the people waiting alone.
     * @param  EventWalkInCodes  $walkInCodes  Whether an event walk-in code still lets a person in.
     * @param  Dispatcher  $jobs  Pushes the email to an address refused for a block.
     * @param  AfterTransactions  $after  Pushes it once the call's transaction has ended.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RegistrationChecks $checks,
        private EventRepository $events,
        private AgeLineCheck $ageLines,
        private PersonAges $ages,
        private Purchases $purchases,
        private LedgerReader $ledger,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
        private WaitlistReader $waitlist,
        private Waitlists $waitlists,
        private WaitlistOpenings $openings,
        private EventWalkInCodes $walkInCodes,
        private Dispatcher $jobs,
        private AfterTransactions $after,
    ) {}

    /**
     * Open a purchase of seats, under the event's lock: first the caller's earlier open purchases there,
     * refused while one is being paid and, for a buyer signed in or the one replaced, let go; the checks of registering, in
     * their order, asked of the people as typed or as on record; for a buyer not signed in, the bounds on
     * the seats one address holds there; each seat at the member's price for a member in good standing or
     * in grace and the nonmember's otherwise, and the materials fee; the bound on free seats for the
     * caller's address; then the purchase, held for the setting's seconds.
     *
     * @param  EventPurchaseAsk  $ask  The call.
     * @return StartedPurchase|Refusal A refusal: `invalidArgument` for no seat asked, or for what the event asks
     *                                 and was not typed, or for more than the buyer's own seat with an
     *                                 event walk-in code; `paymentUnderWay` while a charge for the caller's
     *                                 earlier purchase there is not settled; `walkInCodeRefused` for a code
     *                                 that no longer lets the buyer in; what {@see RegistrationChecks}
     *                                 refuses, in its order, `emailRefused` among it, after which the email
     *                                 to the address is pushed; `overLimit` past the seats one address holds
     *                                 or lets lapse there, past the free seats for one address, or past the
     *                                 bounds on open purchases; what the price quote refuses.
     */
    public function start(EventPurchaseAsk $ask): StartedPurchase|Refusal
    {
        try {
            $started = $this->connections->connection()->transaction(fn (): StartedPurchase|Refusal => $this->opening($ask));
        } catch (RegistrationRefused $refused) {
            $started = $refused->refusal;
        }
        if ($started instanceof Refusal && $started->code === RefusalCode::EmailRefused && $ask->email !== null) {
            // Pushed once the outermost transaction has ended, since the refusal rolls the call back.
            $email = $ask->email;
            $this->after->run(function () use ($email): void {
                $this->jobs->dispatch(new SendBlockedRegistrationNotice($email));
            });
        }

        return $started;
    }

    /**
     * Opening, inside its transaction. Where a refusal comes after the buyer's earlier purchases were let
     * go, it is thrown, so letting them go is undone with the rest.
     *
     * @param  EventPurchaseAsk  $ask  The call.
     *
     * @throws RegistrationRefused For a refusal after an earlier purchase was let go.
     */
    private function opening(EventPurchaseAsk $ask): StartedPurchase|Refusal
    {
        $event = Event::query()->whereKey($ask->event->id)->lockForUpdate()->firstOrFail();
        if ($ask->seats() === 0) {
            return StandardRefusals::invalidArgument(['attends' => 'At least one seat is asked: the buyer\'s, a child\'s, or both.'], 'The buyer does not attend and no child is named.');
        }
        if ($ask->guestCount > 0 && ! $ask->attends) {
            return StandardRefusals::invalidArgument(['guestCount' => 'Guests come with a buyer who attends.'], 'A buyer who does not attend brings no guests.');
        }
        if ($ask->seats() > GuestRule::MOST_SEATS_A_CALL) {
            return StandardRefusals::invalidArgument(['guestCount' => 'One purchase seats at most '.GuestRule::MOST_SEATS_A_CALL.', people and guests together.'], 'The people and the guests of one call are more than one call seats.');
        }
        $code = $ask->walkInCode;
        if ($code !== null && $ask->guestCount > 0) {
            return StandardRefusals::invalidArgument(['guestCount' => self::WALK_IN_NO_GUEST], 'A guest is asked with an event walk-in code.');
        }
        $offer = $ask->waitlistEntry === null ? ($ask->buyer === null ? null : $this->waitlist->liveOfferOf($event, $ask->buyer)) : EventWaitlistEntry::query()->whereKey($ask->waitlistEntry->id)->lockForUpdate()->firstOrFail();
        if ($ask->waitlistEntry !== null && ($offer === null || ! $this->waitlist->offerLive($offer))) {
            return new Refusal(RefusalCode::OfferRanOut, 'This seat is no longer held for you. You keep your place on the waitlist.', 'The place holds no live offer.');
        }
        $earlier = $this->letGoEarlier($event, $ask);
        if ($earlier instanceof Refusal) {
            return $earlier;
        }
        $undo = static fn (Refusal $refusal): Refusal => $earlier ? throw new RegistrationRefused($refusal) : $refusal;
        // Asked once the caller's own earlier purchase with the code is let go, so they keep its seat.
        $refusal = $code === null ? null : $this->walkInCodes->refusalAt($code, $event);
        $refusal ??= $ask->buyer === null ? $this->typedRefusal($event, $ask) : $this->checks->firstRefusal($event, $this->onRecord($ask), $ask->buyer, $ask->guestCount, lock: true, walkIn: $code !== null);
        if ($refusal !== null && $refusal->code === RefusalCode::EventFull && $offer?->offer_shared === true) {
            // A seat offered to everyone waiting that another place took first.
            $refusal = new Refusal(RefusalCode::OfferRanOut, 'This seat is no longer held for you. You keep your place on the waitlist.', 'A shared offer whose seat another place took.');
        }
        $standing = $offer ?? ($ask->buyer !== null ? $this->waitlist->standingOf($event, $ask->buyer) : $this->waitlist->standingOfAddress($event, $ask->email));
        $refusal ??= $code === null ? $this->openings->refusal($event, $standing !== null) : null;
        if ($refusal !== null) {
            return $undo($refusal);
        }
        $ids = $ask->levelIds();
        $levels = $ids === null
            ? StandardRefusals::invalidArgument(['pricingLevelIds' => 'One option for each person registered.'], 'More pricing levels were named than people are seated.')
            : $this->checks->chosenLevels($event, $ids, $ask->guestCount, 'pricingLevelIds', offer: $offer);
        if ($levels instanceof Refusal && $levels->code === RefusalCode::PricingLevelSoldOut && $offer?->offer_shared === true) {
            // A seat of a level offered to everyone waiting for it that another place took first.
            $levels = new Refusal(RefusalCode::OfferRanOut, 'This seat is no longer held for you. You keep your place on the waitlist.', 'A shared offer of a pricing level whose seat another place took.');
        }
        if ($levels instanceof Refusal) {
            return $undo($levels);
        }
        $reserved = $code === null ? $this->openings->levelsRefusal($event, $standing, $levels) : null;
        if ($reserved !== null) {
            return $undo($reserved);
        }
        $held = $ask->buyer === null && $code === null ? $this->heldFromAddressRefusal($event, $ask) : null;
        if ($held !== null) {
            return $undo($held);
        }
        $details = $this->priced($event, $ask, $levels);
        $items = $this->items($event, $details);
        if ($items === [] && $ask->waitlistEntry === null && $code === null) {
            $over = $this->freeSeatsOver($event, $ask);
            if ($over !== null) {
                return $undo($over);
            }
        }
        $now = $this->days->now();
        $expiresAt = $now->modify('+'.$this->settings->integer(RegistrationSettings::SEAT_HOLD_SECONDS).' seconds');
        if ($ask->waitlistEntry !== null && $offer->offer_expires_at !== null && $offer->offer_expires_at > $expiresAt) {
            $expiresAt = $offer->offer_expires_at->toDateTimeImmutable();
        }
        $opened = $this->purchases->open(new NewPurchase(
            PurchaseType::EventRegistration,
            new PurchaseSubject(PurchaseSubjectType::Event, $event->public_id, $this->title($event)),
            $ask->seats(),
            $ask->buyer,
            $ask->buyer === null ? $ask->name : null,
            $ask->buyer === null ? $ask->email : null,
            $items,
            self::SAVES_METHOD,
            $expiresAt,
            $details->toArray(),
            $ask->buyer,
            $ask->callerAddress,
        ));
        if ($opened instanceof Refusal) {
            return $undo($opened);
        }
        // The code is written only where one is given, since none exists while its column is pending.
        $eventPurchase = new EventPurchase(['purchase_id' => $opened->view->purchase->id, 'event_id' => $event->id, ...($code === null ? [] : ['event_walk_in_code_id' => $code->id])]);
        $eventPurchase->save();
        // The seats it holds of each level, the buyer's guests at the buyer's, counted with the level's own (EVT-43).
        $byLevel = [];
        foreach ($levels as $place => $level) {
            $byLevel[$level->key] = ($byLevel[$level->key] ?? 0) + 1 + ($place === 0 ? $ask->guestCount : 0);
        }
        foreach ($byLevel as $levelKey => $seats) {
            (new EventPurchaseSeat(['event_purchase_id' => $eventPurchase->id, 'pricing_level_id' => $levelKey, 'seats' => $seats]))->save();
        }
        if ($offer !== null) {
            $this->waitlists->accepted($offer, ActedBy::personOrSystem($ask->buyer), $opened->view->purchase->id);
        }
        $this->waitlists->taken($event, $offer === null ? $standing : null, ActedBy::personOrSystem($ask->buyer), $opened->view->purchase->id);
        $this->log->info('Seats at an event held by a purchase', ['purchaseId' => $opened->view->purchase->public_id, 'eventId' => $event->public_id, 'seats' => $ask->seats()]);

        return $opened;
    }

    /**
     * The caller's earlier open purchases of seats at the event, under its lock and before its checks: a
     * charge not settled for one refuses, and a buyer signed in has their own canceled, so their earlier
     * hold is not counted against them. A typed buyer's are left as they are, but for the one whose secret
     * they proved, which is replaced.
     *
     * @param  Event  $event  The event, locked.
     * @param  EventPurchaseAsk  $ask  The call.
     * @return Refusal|bool `paymentUnderWay`; otherwise whether any was let go.
     */
    private function letGoEarlier(Event $event, EventPurchaseAsk $ask): Refusal|bool
    {
        $open = $ask->buyer === null
            ? ($ask->email === null ? [] : $this->openFor($event, [], $this->purchases->emailDigest($ask->email)))
            : $this->openFor($event, [$ask->buyer, ...$ask->attendees], null);
        $refusal = $this->underWayOf($open);
        if ($refusal !== null) {
            return $refusal;
        }
        $letGo = false;
        if ($ask->replacing !== null) {
            $replaced = $this->purchases->replace($ask->replacing);
            if ($replaced !== null) {
                return $replaced;
            }
            $letGo = true;
        }
        foreach ($ask->buyer === null ? [] : $open as $purchase) {
            if ($purchase->buyer_person_id === $ask->buyer?->id) {
                $this->purchases->endAsCanceled($this->purchases->locked($purchase));
                $letGo = true;
            }
        }

        return $letGo;
    }

    /**
     * The refusal past the bounds of the seats one caller's address not signed in holds at one event
     * (SEC-13): the seats its open purchases there hold with the ones asked now, and its holds there in the
     * last day that ended, expired or canceled, with no checkout begun.
     *
     * @param  Event  $event  The event, locked, so two calls from one address count in turn.
     * @param  EventPurchaseAsk  $ask  The call.
     */
    private function heldFromAddressRefusal(Event $event, EventPurchaseAsk $ask): ?Refusal
    {
        $digest = $this->purchases->addressDigest($ask->callerAddress);
        $held = (int) $this->purchases->openNow()->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->where('event_purchases.event_id', $event->id)->where('purchases.address_digest', $digest)->sum('purchases.quantity');
        $now = $this->days->now();
        $lapsed = EventPurchase::query()->join('purchases', 'purchases.id', '=', 'event_purchases.purchase_id')
            ->where('event_purchases.event_id', $event->id)
            ->where('purchases.address_digest', $digest)
            ->where('purchases.created_at', '>', $now->modify('-'.self::LAPSED_SPAN_SECONDS.' seconds')->format(self::MOMENT_FORMAT))
            ->whereNull('purchases.completed_at')->whereNull('purchases.unfulfilled_reason')
            ->where(static function (Builder $ended) use ($now): void {
                $ended->whereNotNull('purchases.canceled_at')->orWhere('purchases.expires_at', '<=', $now->format(self::MOMENT_FORMAT));
            })
            ->whereNotExists(static function (QueryBuilder $checkout): void {
                $checkout->from('checkouts')->whereColumn('checkouts.purchase_id', 'purchases.id');
            })->count();
        if ($held + $ask->seats() <= $this->settings->integer(RegistrationSettings::SEATS_HELD_PER_ADDRESS) && $lapsed < $this->settings->integer(RegistrationSettings::HOLDS_LAPSED_PER_ADDRESS)) {
            return null;
        }
        $this->log->warning('Seats held from one address refused past its bounds', ['eventId' => $event->public_id, 'held' => $held, 'lapsed' => $lapsed]);
        $over = StandardRefusals::overLimit();

        return new Refusal($over->code, 'Too many seats at this event were held from here and not taken. Try again later, or ask an admin.', 'One address not signed in holds too many seats at this event, or let too many holds there lapse in a day (SEC-13).');
    }

    /**
     * The event a purchase of seats is for, by what it buys from; null for a purchase of no event.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function eventOf(Purchase $purchase): ?Event
    {
        return $purchase->subject_type === PurchaseSubjectType::Event ? Event::query()->where('public_id', $purchase->subject_reference)->first() : null;
    }

    /**
     * The event of a purchase, locked for the transaction; nothing for a purchase of no event.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function lockEventOf(Purchase $purchase): void
    {
        if ($purchase->subject_type === PurchaseSubjectType::Event) {
            Event::query()->where('public_id', $purchase->subject_reference)->lockForUpdate()->first();
        }
    }

    /**
     * The seats the open purchases of some events hold: each purchase's quantity while it is open, until
     * its time or while a charge for it is not settled. Worked out when asked and never stored, so nothing
     * lets a seat go.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, int> By row key; an event none holds is left out.
     */
    public function heldSeats(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }

        return array_map(static fn (mixed $held): int => (int) $held, $this->purchases->openNow()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->whereIn('event_purchases.event_id', $eventKeys)
            ->selectRaw('event_purchases.event_id, sum(purchases.quantity) as held')
            ->groupBy('event_purchases.event_id')->pluck('held', 'event_purchases.event_id')->all());
    }

    /**
     * The seats the open purchases of some events hold of each pricing level, as {@see heldSeats()} counts
     * them: each purchase's seats of each level while it is open.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, array<int, int>> By the events' row keys, then by the levels' row keys; an event or a level none holds is left out.
     */
    public function heldSeatsByLevel(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $held = [];
        foreach ($this->purchases->openNow()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->join('event_purchase_seats', 'event_purchase_seats.event_purchase_id', '=', 'event_purchases.id')
            ->whereIn('event_purchases.event_id', $eventKeys)
            ->selectRaw('event_purchases.event_id, event_purchase_seats.pricing_level_id, sum(event_purchase_seats.seats) as held')
            ->groupBy('event_purchases.event_id', 'event_purchase_seats.pricing_level_id')->toBase()->get() as $row) {
            /** @var object{event_id: int, pricing_level_id: int, held: int|string} $row */
            $held[(int) $row->event_id][(int) $row->pricing_level_id] = (int) $row->held;
        }

        return $held;
    }

    /**
     * The open purchases of seats at an event that are some people's or an email's (docs/design.md
     * EVT-6): those whose buyer on record is one of the people, that name one of them as a child, or that
     * hold the email's digest. Asked under the event's lock, which every path that orders a charge for
     * one takes first, so whether one is being paid holds until the caller's transaction ends.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<Person>  $people  The people.
     * @param  ?string  $emailDigest  The keyed digest of an email typed; null for none.
     * @return list<Purchase> Oldest first.
     */
    public function openFor(Event $event, array $people, ?string $emailDigest): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $open = $this->purchases->openNow()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->where('event_purchases.event_id', $event->id)
            ->where(static function (Builder $theirs) use ($emailDigest): void {
                $theirs->whereNotNull('purchases.buyer_person_id');
                if ($emailDigest !== null) {
                    $theirs->orWhere('purchases.email_digest', $emailDigest);
                }
            })
            ->orderBy('purchases.id')->select('purchases.*')->get()->all();
        $found = [];
        foreach ($open as $purchase) {
            $theirs = ($emailDigest !== null && $purchase->email_digest === $emailDigest) || in_array($purchase->buyer_person_id, $keys, true)
                || ($purchase->buyer_person_id !== null && array_intersect(self::detailsOf($this->purchases->getDetails($purchase)->typed())->attendeeIds, $ids) !== []);
            if ($theirs) {
                $found[] = $purchase;
            }
        }

        return $found;
    }

    /**
     * Let go each open purchase of seats at an event that would seat a person about to be registered
     * another way (docs/design.md EVT-6): its buyer on record where the buyer attends, or a child on record
     * it names. Inside the registering transaction, under the event's lock, each such purchase locked in
     * turn as placing locks them, so a checkout begun for one is then refused as run out. While a charge
     * for any open purchase of those people there is not settled, nothing registers them.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<Person>  $people  The people being registered.
     * @return ?Refusal `paymentUnderWay` while a charge for one is not settled, and nothing is let go;
     *                  null once each is canceled.
     */
    public function letGoSeatsOf(Event $event, array $people): ?Refusal
    {
        $open = $this->openFor($event, $people, null);
        $refusal = $this->underWayOf($open);
        if ($refusal !== null) {
            return $refusal;
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        foreach ($open as $purchase) {
            $details = self::detailsOf($this->purchases->getDetails($purchase)->typed());
            if (($details->attends && in_array($purchase->buyer_person_id, $keys, true)) || array_intersect($details->attendeeIds, $ids) !== []) {
                $this->purchases->endAsCanceled($this->purchases->locked($purchase));
                $this->log->info('An open purchase of seats was let go, as its people registered another way', ['purchaseId' => $purchase->public_id, 'eventId' => $event->public_id]);
            }
        }

        return null;
    }

    /**
     * The refusal while a charge for any of some open purchases is not settled.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return ?Refusal `paymentUnderWay`; null where none is being paid.
     */
    public function underWayOf(array $purchases): ?Refusal
    {
        foreach ($purchases as $purchase) {
            if ($this->purchases->chargeUnderWay($purchase)) {
                return self::paymentUnderWay();
            }
        }

        return null;
    }

    /**
     * The events, of some, at which a purchase of seats a person bought is open with a charge for it not
     * settled: read for the person's own view of each event, in one query.
     *
     * @param  Person  $person  The buyer.
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return list<int> The row keys of those events, each once.
     */
    public function payingAt(Person $person, array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $unsettled = Purchases::unsettled();

        return array_values(array_unique(array_map(static fn (mixed $key): int => (int) $key, $this->purchases->openNow()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->whereIn('event_purchases.event_id', $eventKeys)
            ->where('purchases.buyer_person_id', $person->id)
            ->whereExists(static function (QueryBuilder $charge) use ($unsettled): void {
                $charge->from('checkouts')->join('charges', 'charges.public_id', '=', 'checkouts.charge_reference')
                    ->whereColumn('checkouts.purchase_id', 'purchases.id')->whereNotNull('checkouts.completed_at')->whereIn('charges.state', $unsettled);
            })->pluck('event_purchases.event_id')->all())));
    }

    /**
     * The refusal of a seat while a payment for one at the same event is going through.
     */
    public static function paymentUnderWay(): Refusal
    {
        return new Refusal(RefusalCode::PaymentUnderWay, 'A payment for a seat at this event is still going through. Wait for it to finish.', 'A charge for an open purchase of seats for the same person or email at this event is not settled.');
    }

    /**
     * The details kept of a purchase of seats.
     *
     * @param  array<string, mixed>  $typed  What the purchases part kept as the type's own.
     */
    public static function detailsOf(array $typed): EventPurchaseDetails
    {
        return EventPurchaseDetails::fromArray($typed);
    }

    /**
     * The checks of a buyer nobody signed in: what the event asks that was not typed, a guardian who is an
     * adult, a signed-in caller's fields left out, then the checks of registering asked of the people typed.
     *
     * @param  Event  $event  The event, locked.
     * @param  EventPurchaseAsk  $ask  The call.
     */
    private function typedRefusal(Event $event, EventPurchaseAsk $ask): ?Refusal
    {
        $rules = $this->events->rulesOf($event);
        $missing = [];
        if ($ask->name === null || trim($ask->name) === '') {
            $missing['name'] = 'Your name is needed.';
        }
        if ($ask->email === null) {
            $missing['email'] = 'An email address is needed, for the confirmation.';
        }
        if ($ask->attendees !== []) {
            $missing['attendeeIds'] = 'Sign in to register people on your family account.';
        }
        if ($ask->dateOfBirth === null && (($ask->attends && $this->ageLines->asksAge($rules->whoCanCome->ageLines)) || $ask->typedChildren !== [])) {
            $missing['dateOfBirth'] = $ask->typedChildren !== [] ? 'Your date of birth is needed, as the guardian of the children you register.' : 'This event depends on age, so your date of birth is needed.';
        }
        if ($missing !== []) {
            return StandardRefusals::invalidArgument($missing, 'A field the event asks of a buyer nobody signed in was not sent, or one only a signed-in caller sends was.');
        }
        if ($ask->typedChildren !== [] && $ask->dateOfBirth !== null && ! $this->ages->isKnownAdult(new Person(['name' => (string) $ask->name, 'date_of_birth' => $ask->dateOfBirth->format('Y-m-d')]))) {
            return new Refusal(RefusalCode::GuardianNeeded, 'Children are registered by a parent or guardian who is an adult.', 'A buyer under 18 registers no children.', ['dateOfBirth' => 'A guardian is 18 or older.']);
        }
        $attendees = [];
        if ($ask->attends) {
            $attendees[] = new TypedAttendee((string) $ask->name, $ask->dateOfBirth, true, 'dateOfBirth');
        }
        foreach ($ask->typedChildren as $place => $child) {
            $attendees[] = new TypedAttendee($child->name, $child->dateOfBirth, false, "children.{$place}");
        }

        return $this->checks->firstRefusalOfTyped($event, $attendees, $ask->attends, $ask->guestCount, $ask->waitlistEntry === null ? null : $this->waitlist->find($ask->waitlistEntry->public_id), $ask->walkInCode !== null, $ask->email);
    }

    /**
     * The people on record a signed-in buyer registers: themselves where they attend, then each child.
     *
     * @param  EventPurchaseAsk  $ask  The call.
     * @return list<Person>
     */
    private function onRecord(EventPurchaseAsk $ask): array
    {
        return [...($ask->attends && $ask->buyer !== null ? [$ask->buyer] : []), ...$ask->attendees];
    }

    /**
     * The details a purchase keeps: who attends, what was typed, and each seat's level and price: of the
     * level chosen, the member's for a person on record in good standing or in grace, and the nonmember's
     * otherwise, or the member's where the level has none for nonmembers.
     *
     * @param  Event  $event  The event.
     * @param  EventPurchaseAsk  $ask  The call.
     * @param  list<PricingLevelDetails>  $levels  The level of each person seated, in order.
     */
    private function priced(Event $event, EventPurchaseAsk $ask, array $levels): EventPurchaseDetails
    {
        $people = [];
        if ($ask->attends) {
            $people[0] = $ask->buyer;
        }
        foreach ($ask->buyer === null ? $ask->typedChildren : $ask->attendees as $place => $child) {
            $people[$place + 1] = $child instanceof Person ? $child : null;
        }
        $priceFor = [];
        $prices = [];
        $levelKeys = [];
        $fees = [];
        // The prices as they stand when the purchase opens, a class's its course's: the purchase keeps them
        // and bills them, whatever the course is changed to while it is open.
        $rules = $this->events->rulesOf($event);
        $currency = $this->ledger->currency();
        foreach (array_keys($people) as $place => $attendee) {
            $person = $people[$attendee];
            $level = $levels[$place];
            $for = $person === null ? EventPriceFor::Nonmember : $this->checks->priceFor($person);
            $charge = RegistrationChecks::seatCharge($rules, $level, $for);
            $priceFor[$attendee] = $for;
            $prices[$attendee] = $charge->seat ?? new Money(0, $currency);
            $levelKeys[$attendee] = $level->key;
            $fees[$attendee] = $charge->materialsFee !== null;
        }
        $lineAttendees = [];
        if (in_array(true, $fees, true) || array_sum(array_map(static fn (Money $price): int => $price->amount, $prices)) > 0) {
            foreach (array_keys($prices) as $attendee) {
                $lineAttendees[] = $attendee;
                if ($fees[$attendee]) {
                    $lineAttendees[] = $attendee;
                }
            }
        }

        return new EventPurchaseDetails(
            $ask->attends,
            $ask->buyer === null ? $ask->dateOfBirth : null,
            $ask->buyer === null ? $ask->typedChildren : [],
            array_map(static fn (Person $child): string => $child->public_id, $ask->attendees),
            $priceFor,
            $prices,
            $lineAttendees,
            $ask->guestCount,
            $levelKeys,
        );
    }

    /**
     * The things to bill, priced for the event until completing the purchase makes the registrations they
     * bill: each seat and, where the event has one, each materials fee, in the order of the details'
     * lines. None where every seat is free and nothing is charged for materials. A line's words name no
     * person.
     *
     * @param  Event  $event  The event.
     * @param  EventPurchaseDetails  $details  The seats and their prices.
     * @return list<DueItem>
     */
    private function items(Event $event, EventPurchaseDetails $details): array
    {
        $title = $this->title($event);
        $rules = $this->events->rulesOf($event);
        $items = [];
        $seen = [];
        foreach ($details->lineAttendees as $attendee) {
            // The fee is billed by the rule a code's read answers, so what it shows is what is billed, and
            // each line in the class the event's rules set it apart in.
            $level = $rules->levelOfKey($details->levelKeys[$attendee] ?? -1) ?? $rules->first();
            $charge = RegistrationChecks::seatCharge($rules, $level, $details->priceFor[$attendee]);
            // A child's lines name the child on record, by whom a discount for an affiliation is
            // judged; the buyer's are the payer's.
            $personId = $attendee === 0 ? null : ($details->attendeeIds[$attendee - 1] ?? null);
            if (! isset($seen[$attendee])) {
                $seen[$attendee] = true;
                $items[] = $charge->seatItem($event->public_id, $title, $details->prices[$attendee], $personId);
            } else {
                $fee = $charge->materialsItem($event->public_id, $title, $personId);
                if ($fee !== null) {
                    $items[] = $fee;
                }
            }
        }

        return $items;
    }

    /**
     * The refusal past the free seats one address is given at one event in a day (SEC-13): the seats of
     * every purchase from that address at that event with nothing to pay, completed or still open, made
     * within the span, and the ones asked now, guests among them. The bound is the setting, or one
     * registration with all the guests the event takes where that is more.
     *
     * @param  Event  $event  The event, locked, so two calls from one address count in turn.
     * @param  EventPurchaseAsk  $ask  The call.
     */
    private function freeSeatsOver(Event $event, EventPurchaseAsk $ask): ?Refusal
    {
        $now = $this->days->now();
        $given = (int) EventPurchase::query()->join('purchases', 'purchases.id', '=', 'event_purchases.purchase_id')
            ->where('event_purchases.event_id', $event->id)
            ->where('purchases.address_digest', $this->purchases->addressDigest($ask->callerAddress))
            ->where('purchases.total_amount', 0)
            ->whereNull('purchases.canceled_at')->whereNull('purchases.unfulfilled_reason')
            ->where('purchases.created_at', '>', $now->modify('-'.self::FREE_SEATS_SPAN_SECONDS.' seconds')->format(self::MOMENT_FORMAT))
            ->where(static function (Builder $given) use ($now): void {
                $given->whereNotNull('purchases.completed_at')->orWhere('purchases.expires_at', '>', $now->format(self::MOMENT_FORMAT));
            })->sum('purchases.quantity');
        $bound = max($this->settings->integer(RegistrationSettings::FREE_SEATS_PER_ADDRESS), 1 + $this->checks->guestLimitOf($event));
        if ($given + $ask->seats() <= $bound) {
            return null;
        }
        $this->log->warning('Free seats refused past the bound for one address', ['eventId' => $event->public_id]);
        $over = StandardRefusals::overLimit();

        return new Refusal($over->code, 'Too many free seats at this event were taken from here today. Try again tomorrow, or ask an admin.', 'The free seats one address is given at one event in a day are taken (SEC-13).');
    }

    /**
     * An event's title as a line or a purchase repeats it.
     *
     * @param  Event  $event  The event.
     */
    private function title(Event $event): string
    {
        return mb_substr($this->events->rulesOf($event)->title, 0, self::TITLE_LENGTH);
    }
}
