<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\EarlierRegistration;
use App\Http\Resources\Registrations\LinkedRegistration;
use App\Http\Resources\Registrations\RegistrationRestsOn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRules;
use App\Support\Events\EventRuleSet;
use App\Support\Registrations\ClassSeat;
use App\Support\Registrations\LinkedSeat;
use App\Support\Registrations\RestingOn;

/**
 * What a registration rests on and which registrations are linked to it, as the API gives them
 * (docs/design.md CERT-5, EVT-7): each registration by its id with its event's id and title, the earlier
 * one it rests on with the day its last meeting ends and a linked one with the day its first starts, where
 * the organization is.
 */
final readonly class OnItsWayResources
{
    /**
     * @param  EventRules  $rules  Each event's title, a class's its course's name.
     * @param  EventDays  $days  The day a moment falls on where the organization is.
     * @param  CertificationsOnTheWay  $onItsWay  What each registration rests on, and which are linked to it.
     */
    public function __construct(
        private EventRules $rules,
        private EventDays $days,
        private CertificationsOnTheWay $onItsWay,
    ) {}

    /**
     * What each of some registrations rests on and which registrations are linked to it, as the API gives
     * them: for a whole page in a fixed number of statements, however many of them rest on another.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>}> By the registration's row key, every one given.
     */
    public function ofEach(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $found = $this->onItsWay->restsOnAndLinked($registrations);
        $seats = array_merge(
            array_map(static fn (RestingOn $resting): ClassSeat => $resting->earlier, array_merge([], ...array_values($found['restsOn']))),
            array_map(static fn (LinkedSeat $linked): ClassSeat => $linked->seat, array_merge([], ...array_values($found['linked']))),
        );
        $titles = $this->titles($seats);
        $resources = [];
        foreach ($registrations as $registration) {
            $resources[$registration->id] = [
                'restsOn' => $this->restsOnWith($found['restsOn'][$registration->id] ?? [], $titles),
                'linked' => $this->linkedWith($found['linked'][$registration->id] ?? [], $titles),
            ];
        }

        return $resources;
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
            Reference::of($resting->certification),
            new EarlierRegistration(
                $resting->earlier->registration->publicId(),
                Reference::byId($resting->earlier->event->publicId(), $titles[$resting->earlier->event->id]),
                $resting->earlier->lastEnd === null ? '' : $this->days->dayOf($resting->earlier->lastEnd),
            ),
        ), $restsOn);
    }

    /**
     * The registrations linked to a registration, in the order given.
     *
     * @param  list<LinkedSeat>  $linked  Their seats, each with how it is linked.
     * @return list<LinkedRegistration>
     */
    public function linked(array $linked): array
    {
        return $this->linkedWith($linked, $this->titles(array_map(static fn (LinkedSeat $one): ClassSeat => $one->seat, $linked)));
    }

    /**
     * The registrations linked to a registration, in the order given, with their events' titles read
     * already.
     *
     * @param  list<LinkedSeat>  $linked  Their seats, each with how it is linked.
     * @param  array<int, string>  $titles  The titles of the events, by the event's row key.
     * @return list<LinkedRegistration>
     */
    private function linkedWith(array $linked, array $titles): array
    {
        return array_map(fn (LinkedSeat $one): LinkedRegistration => new LinkedRegistration(
            $one->seat->registration->publicId(),
            Reference::byId($one->seat->event->publicId(), $titles[$one->seat->event->id]),
            $one->seat->firstStart === null ? '' : $this->days->dayOf($one->seat->firstStart),
            $one->link,
        ), $linked);
    }

    /**
     * The registrations linked to a registration, as a refusal of its cancel carries them.
     *
     * @param  list<LinkedSeat>  $linked  Their seats, each with how it is linked.
     * @return list<array{id: string, eventId: string, eventTitle: string, startsOn: string, link: string}>
     */
    public function linkedFields(array $linked): array
    {
        return array_map(static fn (LinkedRegistration $one): array => [
            'id' => $one->id->value,
            'eventId' => $one->event->id->value,
            'eventTitle' => $one->event->name,
            'startsOn' => $one->startsOn,
            'link' => $one->link->value,
        ], $this->linked($linked));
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
