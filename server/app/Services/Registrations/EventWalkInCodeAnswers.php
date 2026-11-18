<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Registrations\AttendeeSummary;
use App\Http\Resources\Registrations\EventWalkInCode as EventWalkInCodeAnswer;
use App\Http\Resources\Registrations\EventWalkInCodeRegistration;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventWalkInCode;
use App\Support\PublicId;

/**
 * The answers of event walk-in codes (docs/design.md EVT-40): each with its event's id and where it stands,
 * and, for a list of an event's codes, who made it and the registration made with it, for a page in a
 * fixed number of statements.
 */
final readonly class EventWalkInCodeAnswers
{
    /**
     * @param  EventWalkInCodes  $codes  Where each stands.
     */
    public function __construct(private EventWalkInCodes $codes) {}

    /**
     * The answer of a code by itself, as the press that made it or the read gives it.
     *
     * @param  EventWalkInCode  $code  The code.
     * @param  ?string  $secret  Its secret, for the press that made it alone; null for any other answer.
     */
    public function one(EventWalkInCode $code, #[\SensitiveParameter] ?string $secret = null): EventWalkInCodeAnswer
    {
        $standing = $this->codes->statusesOf([$code])[$code->id];

        return new EventWalkInCodeAnswer($code->publicId(), self::eventIdOf($code), $code->created_at, $code->expires_at, $standing->status, $secret);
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
