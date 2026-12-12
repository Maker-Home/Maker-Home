<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Events\EventPriceFor;
use App\Enums\Registrations\EventWalkInCodeStatus;
use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarOther;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\EventWalkInCode as EventWalkInCodeResource;
use App\Http\Resources\Registrations\EventWalkInCodeRegistration;
use App\Http\Resources\Registrations\EventWalkInCodeYours;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventRepository;
use App\Services\Events\EventResources;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Events\RegistrationOther;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\SeatCharge;

/**
 * The answers of event walk-in codes (docs/design.md EVT-40): each with its event's id and where it stands,
 * and, for a list of an event's codes, who made it and the registrations made with it, for a page in a
 * fixed number of statements; and, to a caller who reads one, the event it lets them into and what their
 * own seat costs them while it is theirs to use, and to a signed-in caller what it is to them.
 */
final readonly class EventWalkInCodeResources
{
    /** How long the words of a line's event title are, as both ways of registering cut them. */
    private const int TITLE_LENGTH = 150;

    /**
     * @param  EventWalkInCodes  $codes  Where each stands, and whether one would let a person in.
     * @param  RegistrationChecks  $checks  The checks of registering, with what a code lifts, and what is still to sign.
     * @param  EventPurchases  $purchases  Whether a payment for seats the caller bought at the event is going through.
     * @param  RosterAuthorization  $authorization  Whose registrations the caller is given, as the roster gives them.
     * @param  EventResources  $events  The event, as reading it by its id answers it.
     * @param  EventAudiences  $audiences  Which price the caller would pay, and whether they are a member.
     * @param  EventRepository  $repository  The event's prices as they stand.
     * @param  PriceQuotes  $quotes  The price quote both ways of registering are billed by.
     * @param  MembershipDays  $days  Today, the day a quote is asked for.
     * @param  LedgerReader  $ledger  The currency the organization charges in, for a seat that costs nothing, and the reader's credit to spend.
     * @param  RegistrationDetailsReader  $details  The other people a reader may register with the code.
     * @param  BatchVisibility  $visible  What the reader sees of those people's names, read for them all at once.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private RegistrationChecks $checks,
        private EventPurchases $purchases,
        private RosterAuthorization $authorization,
        private EventResources $events,
        private EventAudiences $audiences,
        private EventRepository $repository,
        private PriceQuotes $quotes,
        private MembershipDays $days,
        private LedgerReader $ledger,
        private RegistrationDetailsReader $details,
        private BatchVisibility $visible,
    ) {}

    /**
     * The answer of a code by itself, as the press that made it gives it, with its secret.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  string  $secret  Its secret, given by the press that made it alone.
     */
    public function one(EventWalkInCode $code, #[\SensitiveParameter] string $secret): EventWalkInCodeResource
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];

        return new EventWalkInCodeResource($code->publicId(), self::eventIdOf($code), $code->created_at, $code->expires_at, $standing->status, $secret);
    }

    /**
     * The answer of a code to a caller who read it with its secret: with the event it lets them into,
     * answered whole as reading it by its id answers it, an event for members included, and what its one
     * seat costs them, while the code is `open`, or `paying` or `used` by their own purchase or registration.
     * A draft or a private event is left out, as reading it answers it not found, and so is the event of a
     * code that has ended or is another person's.
     *
     * @param  EventWalkInCode  $code  The code, its secret proven.
     * @param  Caller  $caller  Who reads it.
     * @param  ?Person  $reader  The person signed in, who is told what it is to them; null for none.
     * @param  ?string  $levelId  The pricing level the price is for; null, or one the event does not offer, for its first offered (EVT-43).
     */
    public function read(EventWalkInCode $code, Caller $caller, ?Person $reader, ?string $levelId = null): EventWalkInCodeResource
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];
        $event = Event::query()->whereKey($code->event_id)->firstOrFail();
        $theirs = $standing->status === EventWalkInCodeStatus::Open || ($reader !== null && $standing->isOwnedBy($reader->id));
        $shown = $theirs && $event->published_at !== null && ! $event->private;
        $answer = $shown ? $this->events->calendar([$event], $this->audiences->viewerOf($caller), $reader, byId: true, asking: $caller, audienceLifted: true)[0] : null;
        $price = $shown ? $this->charged($event, $reader, $levelId) : null;
        // The reader's credit comes off it, as registering with the code works it out (PAY-32).
        $credit = $price === null ? null : new MoneyResource($reader === null ? 0 : $this->ledger->creditApplied($reader, $price->amount), $price->currency);

        return new EventWalkInCodeResource(
            $code->publicId(),
            $event->publicId(),
            $code->created_at,
            $code->expires_at,
            $standing->status,
            yours: $reader === null ? null : $this->yours($code, $reader, $caller),
            event: $answer,
            price: $price,
            creditApplied: $credit,
            amountDue: $price === null || $credit === null ? null : MoneyResource::of(new Money($price->amount, $price->currency)->minus(new Money($credit->amount, $credit->currency))),
        );
    }

    /**
     * What one seat with a code is charged to a reader, tax included: the price quote's total for the seat
     * and the materials fee, the lines both ways of registering bill ({@see SeatCharge::items()}), for the
     * reader as the payer, or for nobody named where nobody is signed in. An amount of 0 where there is
     * nothing to pay, and null where the quote is refused, so no amount is shown that would not be charged
     * and a price that cannot be said is not taken for nothing.
     *
     * @param  Event  $event  The event.
     * @param  ?Person  $reader  The person signed in; null for none.
     * @param  ?string  $levelId  The pricing level of the seat; null, or one the event does not offer, for its first offered.
     */
    private function charged(Event $event, ?Person $reader, ?string $levelId): ?MoneyResource
    {
        $rules = $this->repository->rulesOf($event);
        $level = $levelId === null ? null : $rules->level($levelId);
        $level = $level === null || $level->retired ? $rules->first() : $level;
        $charge = RegistrationChecks::seatCharge($rules, $level, $reader === null ? EventPriceFor::Nonmember : $this->checks->priceFor($reader));
        $beforeTax = $charge->total();
        if ($beforeTax === null) {
            return new MoneyResource(0, $this->ledger->currency());
        }
        $currency = $beforeTax->currency;
        $lines = $this->quotes->quote(new PriceRequest($charge->items($event->public_id, mb_substr($rules->title, 0, self::TITLE_LENGTH), new Money(0, $currency), $reader?->public_id), $this->days->today(), $reader?->public_id));
        if ($lines instanceof Refusal) {
            return null;
        }
        $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines));

        return new MoneyResource(max(0, $total), $currency);
    }

    /**
     * What a code is to a person, as registering with it now would answer them, outside any lock: a
     * payment for seats of theirs at the event going through, then a code that no longer lets them in,
     * then the checks of registering with what it lifts; and the other people they may register with it.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who reads it, for what of the others' names they see, read for them all at once.
     */
    private function yours(EventWalkInCode $code, Person $person, Caller $caller): EventWalkInCodeYours
    {
        $event = Event::query()->whereKey($code->event_id)->firstOrFail();
        $refusal = match (true) {
            $this->purchases->payingAt($person, [$event->id]) !== [] => EventPurchases::paymentUnderWay(),
            ! $this->codes->worksFor($code, $person) => EventWalkInCodes::refused(),
            default => $this->checks->firstRefusal($event, [$person], $person, walkIn: true),
        };
        $toSign = $this->checks->toSign($event, $person);
        $others = $this->details->listOthers($person, $event, walkIn: true);
        $seen = $others === [] ? [] : $this->visible->listVisibleClasses($caller, array_map(static fn (RegistrationOther $other): Person => $other->person, $others));

        return new EventWalkInCodeYours(
            $refusal === null,
            $refusal === null ? null : new CalendarMissing($refusal->code, $refusal->message),
            array_map(CalendarToSign::of(...), $toSign),
            array_map(static fn (RegistrationOther $other): CalendarOther => CalendarOther::of($other, $seen[$other->person->public_id] ?? []), $others),
        );
    }

    /**
     * The answers of a list of an event's codes, in the order given. Each confirmed registration made with
     * a used code is named only where the roster gives the caller its person ({@see RosterAuthorization::shown()}),
     * in the order made; the code is `used` either way.
     *
     * @param  list<EventWalkInCode>  $codes  The codes, all of the event.
     * @param  Caller  $caller  Who lists them.
     * @param  Event  $event  The event whose codes they are.
     * @return list<EventWalkInCodeResource>
     */
    public function listed(array $codes, Caller $caller, Event $event): array
    {
        if ($codes === []) {
            return [];
        }
        $standings = $this->codes->statusesOf($codes);
        $used = [];
        foreach ($standings as $standing) {
            array_push($used, ...$standing->registrations);
        }
        $given = array_fill_keys(array_map(static fn (Registration $registration): int => $registration->id, $this->authorization->shown($caller, $event, $used)), true);
        $personKeys = array_map(static fn (EventWalkInCode $code): int => $code->made_by_person_id, $codes);
        foreach ($used as $registration) {
            if (isset($given[$registration->id])) {
                $personKeys[] = $registration->person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $eventId = $event->publicId();

        return array_map(static function (EventWalkInCode $code) use ($standings, $people, $eventId, $given): EventWalkInCodeResource {
            $standing = $standings[$code->id];
            $maker = $people->get($code->made_by_person_id);
            $registrations = [];
            foreach ($standing->registrations as $registration) {
                $registered = isset($given[$registration->id]) ? $people->get($registration->person_id) : null;
                if ($registered instanceof Person) {
                    $registrations[] = new EventWalkInCodeRegistration($registration->publicId(), Reference::onRoster($registered, $registration));
                }
            }

            return new EventWalkInCodeResource(
                $code->publicId(),
                $eventId,
                $code->created_at,
                $code->expires_at,
                $standing->status,
                null,
                $maker instanceof Person ? Reference::of($maker) : null,
                $registrations,
            );
        }, $codes);
    }

    /**
     * The public id of a code's event.
     *
     * @param  EventWalkInCode  $code  The code.
     */
    private static function eventIdOf(EventWalkInCode $code): PublicId
    {
        return Event::query()->whereKey($code->event_id)->firstOrFail()->publicId();
    }
}
