<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Calendar\CalendarMissing;
use App\Http\Resources\Calendar\CalendarToSign;
use App\Http\Resources\Registrations\AttendeeSummary;
use App\Http\Resources\Registrations\EventWalkInCode as EventWalkInCodeAnswer;
use App\Http\Resources\Registrations\EventWalkInCodeRegistration;
use App\Http\Resources\Registrations\EventWalkInCodeYours;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Support\PublicId;

/**
 * The answers of event walk-in codes (docs/design.md EVT-40): each with its event's id and where it stands,
 * and, for a list of an event's codes, who made it and the registration made with it, for a page in a
 * fixed number of statements; and, to a signed-in caller who reads one, what it is to them.
 */
final readonly class EventWalkInCodeAnswers
{
    /**
     * @param  EventWalkInCodes  $codes  Where each stands, and whether one would let a person in.
     * @param  RegistrationChecks  $checks  The checks of registering, with what a code lifts, and the waiver still to sign.
     * @param  EventPurchases  $purchases  Whether a payment for seats the caller bought at the event is going through.
     */
    public function __construct(
        private EventWalkInCodes $codes,
        private RegistrationChecks $checks,
        private EventPurchases $purchases,
    ) {}

    /**
     * The answer of a code by itself, as the press that made it or the read gives it.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  ?string  $secret  Its secret, for the press that made it alone; null for any other answer.
     * @param  ?Person  $reader  The signed-in caller who reads it, who is told what it is to them; null for none.
     */
    public function one(EventWalkInCode $code, #[\SensitiveParameter] ?string $secret = null, ?Person $reader = null): EventWalkInCodeAnswer
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];

        return new EventWalkInCodeAnswer($code->publicId(), self::eventIdOf($code), $code->created_at, $code->expires_at, $standing->status, $secret, yours: $reader === null ? null : $this->yours($code, $reader));
    }

    /**
     * What a code is to a person, as registering with it now would answer them, outside any lock: a
     * payment for seats of theirs at the event going through, then a code that no longer lets them in,
     * then the checks of registering with what it lifts.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  Person  $person  The person.
     */
    private function yours(EventWalkInCode $code, Person $person): EventWalkInCodeYours
    {
        $event = Event::query()->whereKey($code->event_id)->firstOrFail();
        $refusal = match (true) {
            $this->purchases->payingAt($person, [$event->id]) !== [] => EventPurchases::paymentUnderWay(),
            ! $this->codes->worksFor($code, $person) => EventWalkInCodes::refused(),
            default => $this->checks->firstRefusal($event, [$person], $person, walkIn: true),
        };
        $toSign = $this->checks->toSign($event, $person);

        return new EventWalkInCodeYours(
            $refusal === null,
            $refusal === null ? null : new CalendarMissing($refusal->code, $refusal->message),
            $toSign === null ? null : new CalendarToSign($toSign['key'], $toSign['versionNumber']),
        );
    }

    /**
     * The answers of a list of an event's codes, in the order given.
     *
     * @param  list<EventWalkInCode>  $codes  The codes, all of one event.
     * @return list<EventWalkInCodeAnswer>
     */
    public function listed(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $standings = $this->codes->statusesOf($codes);
        $personKeys = array_map(static fn (EventWalkInCode $code): int => $code->made_by_person_id, $codes);
        foreach ($standings as $standing) {
            if ($standing->registration !== null) {
                $personKeys[] = $standing->registration->person_id;
            }
        }
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');
        $eventId = self::eventIdOf($codes[0]);

        return array_map(static function (EventWalkInCode $code) use ($standings, $people, $eventId): EventWalkInCodeAnswer {
            $standing = $standings[$code->id];
            $maker = $people->get($code->made_by_person_id);
            $registration = $standing->registration;
            $registered = $registration === null ? null : $people->get($registration->person_id);

            return new EventWalkInCodeAnswer(
                $code->publicId(),
                $eventId,
                $code->created_at,
                $code->expires_at,
                $standing->status,
                null,
                $maker instanceof Person ? PersonSummary::of($maker) : null,
                $registration !== null && $registered instanceof Person ? new EventWalkInCodeRegistration($registration->publicId(), AttendeeSummary::of($registered, $registration)) : null,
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
