<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Registrations\EarlierRegistration;
use App\Http\Resources\Registrations\HeldUpRegistration;
use App\Http\Resources\Registrations\RegistrationRestsOn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Support\Events\EventRuleSet;
use App\Support\Registrations\ClassSeat;
use App\Support\Registrations\RestingOn;

/**
 * What a registration rests on and what rests on it, as the API gives them (docs/design.md CERT-5,
 * EVT-7): each registration by its id with its event's id and title, the earlier one with the day its
 * last meeting ends and the later one with the day its first starts, where the organization is.
 */
final readonly class OnItsWayAnswers
{
    /**
     * @param  EventRules  $rules  Each event's title, a class's its course's name.
     * @param  EventDays  $days  The day a moment falls on where the organization is.
     * @param  CertificationsOnTheWay  $onItsWay  What each registration rests on, and what rests on it.
     */
    public function __construct(
        private EventRules $rules,
        private EventDays $days,
        private CertificationsOnTheWay $onItsWay,
    ) {}

    /**
     * What each of some registrations rests on and what rests on it, as the API gives them: for a whole
     * page in a fixed number of statements, however many of them rest on another.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{restsOn: list<RegistrationRestsOn>, heldUp: list<HeldUpRegistration>}> By the registration's row key, every one given.
     */
    public function ofEach(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $found = $this->onItsWay->restsOnAndHeldUp($registrations);
        $seats = array_merge(
            array_map(static fn (RestingOn $resting): ClassSeat => $resting->earlier, array_merge([], ...array_values($found['restsOn']))),
            array_merge([], ...array_values($found['heldUp'])),
        );
        $titles = $this->titles($seats);
        $answers = [];
        foreach ($registrations as $registration) {
            $answers[$registration->id] = [
                'restsOn' => $this->restsOnWith($found['restsOn'][$registration->id] ?? [], $titles),
                'heldUp' => $this->heldUpWith($found['heldUp'][$registration->id] ?? [], $titles),
            ];
        }

        return $answers;
    }

    /**
     * What a registration rests on, in the order given.
     *
     * @param  list<RestingOn>  $restsOn  What it rests on.
     * @return list<RegistrationRestsOn>
     */
    public function restsOn(array $restsOn): array
    {
        return $this->restsOnWith($restsOn, $this->titles(array_map(static fn (RestingOn $resting): ClassSeat => $resting->earlier, $restsOn)));
    }

    /**
     * What a registration rests on, in the order given, with its events' titles read already.
     *
     * @param  list<RestingOn>  $restsOn  What it rests on.
     * @param  array<int, string>  $titles  The titles of the events, by the event's row key.
     * @return list<RegistrationRestsOn>
     */
    private function restsOnWith(array $restsOn, array $titles): array
    {
        return array_map(fn (RestingOn $resting): RegistrationRestsOn => new RegistrationRestsOn(
            CertificationSummary::of($resting->certification),
            new EarlierRegistration(
                $resting->earlier->registration->publicId(),
                $resting->earlier->event->publicId(),
                $titles[$resting->earlier->event->id],
                $resting->earlier->lastEnd === null ? '' : $this->days->dayOf($resting->earlier->lastEnd),
            ),
        ), $restsOn);
    }

    /**
     * The later registrations that rest on a registration, in the order given.
     *
     * @param  list<ClassSeat>  $later  Their seats.
     * @return list<HeldUpRegistration>
     */
    public function heldUp(array $later): array
    {
        return $this->heldUpWith($later, $this->titles($later));
    }

    /**
     * The later registrations that rest on a registration, in the order given, with their events'
     * titles read already.
     *
     * @param  list<ClassSeat>  $later  Their seats.
     * @param  array<int, string>  $titles  The titles of the events, by the event's row key.
     * @return list<HeldUpRegistration>
     */
    private function heldUpWith(array $later, array $titles): array
    {
        return array_map(fn (ClassSeat $seat): HeldUpRegistration => new HeldUpRegistration(
            $seat->registration->publicId(),
            $seat->event->publicId(),
            $titles[$seat->event->id],
            $seat->firstStart === null ? '' : $this->days->dayOf($seat->firstStart),
        ), $later);
    }

    /**
     * The later registrations that rest on a registration, as a refusal of its cancel carries them.
     *
     * @param  list<ClassSeat>  $later  Their seats.
     * @return list<array{id: string, eventId: string, eventTitle: string, startsOn: string}>
     */
    public function heldUpFields(array $later): array
    {
        return array_map(static fn (HeldUpRegistration $held): array => [
            'id' => $held->id->value,
            'eventId' => $held->eventId->value,
            'eventTitle' => $held->eventTitle,
            'startsOn' => $held->startsOn,
        ], $this->heldUp($later));
    }

    /**
     * The titles of the seats' events.
     *
     * @param  list<ClassSeat>  $seats  The seats.
     * @return array<int, string> By the event's row key.
     */
    private function titles(array $seats): array
    {
        $events = [];
        foreach ($seats as $seat) {
            $events[$seat->event->id] = $seat->event;
        }

        return $events === [] ? [] : array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of(array_values($events)));
    }
}
