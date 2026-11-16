<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventPriceFor;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Services\EventGround\AgeLineCheck;
use App\Services\Events\EventBook;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Purchases\Purchases;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;
use App\Support\Registrations\EventPurchaseDetails;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Registrations\TypedAttendee;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Seats at an event bought as a purchase (docs/design.md EVT-4, EVT-6, SEC-13, R419, R524): by a nonmember
 * who types who they are, by a parent who registers a child, and by a member paying with a card that is
 * not saved. Opening one makes no person, no registration and no invoice: it holds the seats while it is
 * open, and completing it, by its charge or with nothing to pay, places it through
 * {@see EventPurchaseType}.
 *
 * Opening locks the event's row, so of two buyers wanting its last seat one holds it and the other is
 * refused before anything is made. Its answer and its time are the same whatever is on file: it looks no
 * address up (SEC-16, D214).
 */
final readonly class EventPurchases
{
    /** The most characters of an event's title a line repeats. */
    private const int TITLE_LENGTH = 150;

    /** How far back the free seats one address was given at one event are counted, in seconds: a day. */
    private const int FREE_SEATS_SPAN_SECONDS = 86_400;

    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionInterface  $database  The transaction a purchase is opened in.
     * @param  RegistrationChecks  $checks  The checks of registering, and the price each person pays.
     * @param  EventBook  $events  An event's rules.
     * @param  AgeLineCheck  $ageLines  Whether an event asks a person's age.
     * @param  PersonAges  $ages  Whether a buyer is an adult, to be a guardian.
     * @param  Purchases  $purchases  Opens the purchase, and what stands open.
     * @param  LedgerReader  $ledger  The organization's currency.
     * @param  SettingsReader  $settings  How long a seat is held, and the free seats for one address.
     * @param  MembershipDays  $days  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private RegistrationChecks $checks,
        private EventBook $events,
        private AgeLineCheck $ageLines,
        private PersonAges $ages,
        private Purchases $purchases,
        private LedgerReader $ledger,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Open a purchase of seats, under the event's lock: the checks of registering, in their order, asked
     * of the people as typed or as on record; each seat at the member's price for a member in good
     * standing or in grace and the nonmember's otherwise, and the materials fee; the bound on free seats
     * for the caller's address; then the purchase, held for the setting's seconds.
     *
     * @param  EventPurchaseAsk  $ask  The call.
     * @return StartedPurchase|Refusal A refusal: `malformed` for no seat asked, or for what the event asks
     *                                 and was not typed; what {@see RegistrationChecks} refuses, in its
     *                                 order; `overLimit` past the free seats for one address, or past the
     *                                 bounds on open purchases; what the price quote refuses.
     */
    public function start(EventPurchaseAsk $ask): StartedPurchase|Refusal
    {
        return $this->database->transaction(function () use ($ask): StartedPurchase|Refusal {
            $event = Event::query()->whereKey($ask->event->id)->lockForUpdate()->firstOrFail();
            if ($ask->seats() === 0) {
                return StandardRefusals::malformed(['attends' => 'At least one seat is asked: the buyer\'s, a child\'s, or both.'], 'The buyer does not attend and no child is named.');
            }
            $refusal = $ask->buyer === null ? $this->typedRefusal($event, $ask) : $this->checks->firstRefusal($event, $this->onRecord($ask), $ask->buyer);
            if ($refusal !== null) {
                return $refusal;
            }
            $details = $this->priced($event, $ask);
            $items = $this->items($event, $details);
            if ($items === []) {
                $over = $this->freeSeatsOver($event, $ask);
                if ($over !== null) {
                    return $over;
                }
            }
            $now = $this->days->now();
            $opened = $this->purchases->open(new NewPurchase(
                PurchaseType::EventRegistration,
                new PurchaseSubject(PurchaseSubjectType::Event, $event->public_id, $this->title($event)),
                $ask->seats(),
                $ask->buyer,
                $ask->buyer === null ? $ask->name : null,
                $ask->buyer === null ? $ask->email : null,
                $items,
                false,
                $now->modify('+'.$this->settings->integer(RegistrationSettings::SEAT_HOLD_SECONDS).' seconds'),
                $details->toArray(),
                $ask->buyer,
                $ask->callerAddress,
            ));
            if ($opened instanceof Refusal) {
                return $opened;
            }
            (new EventPurchase(['purchase_id' => $opened->view->purchase->id, 'event_id' => $event->id]))->save();
            $this->log->info('Seats at an event held by a purchase', ['purchaseId' => $opened->view->purchase->public_id, 'eventId' => $event->public_id, 'seats' => $ask->seats()]);

            return $opened;
        });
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
     * Let go each open purchase of seats at an event that would seat a person about to be registered
     * another way (docs/design.md EVT-6): its buyer on record where the buyer attends, or a child on record
     * it names. Inside the registering transaction, under the event's lock, each such purchase locked in
     * turn as placing locks them, so a checkout begun for one is then refused as run out.
     *
     * @param  Event  $event  The event, locked.
     * @param  list<Person>  $people  The people being registered.
     * @return ?Refusal `paymentUnderWay` while a charge for one is not settled, and nothing is let go;
     *                  null once each is canceled.
     */
    public function letGoSeatsOf(Event $event, array $people): ?Refusal
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $open = $this->purchases->openNow()
            ->join('event_purchases', 'event_purchases.purchase_id', '=', 'purchases.id')
            ->where('event_purchases.event_id', $event->id)
            ->whereNotNull('purchases.buyer_person_id')
            ->orderBy('purchases.id')->select('purchases.*')->get()->all();
        $seating = [];
        foreach ($open as $purchase) {
            $details = self::detailsOf($this->purchases->facts($purchase)->typed());
            if (($details->attends && in_array($purchase->buyer_person_id, $keys, true)) || array_intersect($details->childIds, $ids) !== []) {
                $seating[] = $this->purchases->locked($purchase);
            }
        }
        foreach ($seating as $purchase) {
            if ($this->purchases->chargeUnderWay($purchase)) {
                return new Refusal(RefusalCode::PaymentUnderWay, 'A payment for a seat at this event is still going through. Wait for it to finish.', 'A charge for an open purchase of seats for a person registered is not settled.');
            }
        }
        foreach ($seating as $purchase) {
            $this->purchases->endAsCanceled($purchase);
            $this->log->info('An open purchase of seats was let go, as its people registered another way', ['purchaseId' => $purchase->public_id, 'eventId' => $event->public_id]);
        }

        return null;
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
        if ($ask->children !== []) {
            $missing['childIds'] = 'Sign in to register children on record.';
        }
        if ($ask->dateOfBirth === null && (($ask->attends && $this->ageLines->asksAge($rules->whoCanCome->ageLines)) || $ask->typedChildren !== [])) {
            $missing['dateOfBirth'] = $ask->typedChildren !== [] ? 'Your date of birth is needed, as the guardian of the children you register.' : 'This event depends on age, so your date of birth is needed.';
        }
        if ($ask->emergencyContact === null && $rules->waiverAsked) {
            $missing['emergencyContact'] = 'This event asks for someone to call in an emergency.';
        }
        if ($missing !== []) {
            return StandardRefusals::malformed($missing, 'A field the event asks of a buyer nobody signed in was not sent, or one only a signed-in caller sends was.');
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

        return $this->checks->firstRefusalOfTyped($event, $attendees, $ask->attends);
    }

    /**
     * The people on record a signed-in buyer registers: themselves where they attend, then each child.
     *
     * @param  EventPurchaseAsk  $ask  The call.
     * @return list<Person>
     */
    private function onRecord(EventPurchaseAsk $ask): array
    {
        return [...($ask->attends && $ask->buyer !== null ? [$ask->buyer] : []), ...$ask->children];
    }

    /**
     * The details a purchase keeps: who attends, what was typed, and each seat's price: the member's for a
     * person on record in good standing or in grace, and the nonmember's otherwise, or the member's where
     * the event has none for nonmembers.
     *
     * @param  Event  $event  The event.
     * @param  EventPurchaseAsk  $ask  The call.
     */
    private function priced(Event $event, EventPurchaseAsk $ask): EventPurchaseDetails
    {
        $people = [];
        if ($ask->attends) {
            $people[0] = $ask->buyer;
        }
        foreach ($ask->buyer === null ? $ask->typedChildren : $ask->children as $place => $child) {
            $people[$place + 1] = $child instanceof Person ? $child : null;
        }
        $priceFor = [];
        $prices = [];
        $currency = $event->member_price_currency ?? $this->ledger->currency();
        foreach ($people as $attendee => $person) {
            $for = $person === null ? EventPriceFor::Nonmember : $this->checks->priceFor($person);
            $price = $for === EventPriceFor::Member ? $event->memberPrice() : ($event->nonmemberPrice() ?? $event->memberPrice());
            $priceFor[$attendee] = $for;
            $prices[$attendee] = $price ?? new Money(0, $currency);
        }
        $fee = $event->materialsFee();
        $lineAttendees = [];
        if (($fee !== null && $fee->amount > 0) || array_sum(array_map(static fn (Money $price): int => $price->amount, $prices)) > 0) {
            foreach (array_keys($prices) as $attendee) {
                $lineAttendees[] = $attendee;
                if ($fee !== null && $fee->amount > 0) {
                    $lineAttendees[] = $attendee;
                }
            }
        }

        return new EventPurchaseDetails(
            $ask->attends,
            $ask->buyer === null ? $ask->dateOfBirth : null,
            $ask->buyer === null ? $ask->emergencyContact : null,
            $ask->buyer === null ? $ask->typedChildren : [],
            array_map(static fn (Person $child): string => $child->public_id, $ask->children),
            $priceFor,
            $prices,
            $lineAttendees,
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
        $fee = $event->materialsFee();
        $items = [];
        $seen = [];
        foreach ($details->lineAttendees as $attendee) {
            if (! isset($seen[$attendee])) {
                $seen[$attendee] = true;
                $items[] = new DueItem(InvoiceLineType::ClassSeat, $event->public_id, "Seat at {$title}", $details->prices[$attendee]);
            } elseif ($fee !== null) {
                $items[] = new DueItem(InvoiceLineType::MaterialsFee, $event->public_id, "Materials for {$title}", $fee);
            }
        }

        return $items;
    }

    /**
     * The refusal past the free seats one address is given at one event in a day (SEC-13): the seats of
     * every purchase from that address at that event with nothing to pay, completed or still open, made
     * within the span, and the ones asked now.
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
        if ($given + $ask->seats() <= $this->settings->integer(RegistrationSettings::FREE_SEATS_PER_ADDRESS)) {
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
