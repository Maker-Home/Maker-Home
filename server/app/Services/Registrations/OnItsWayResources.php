<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\EarlierRegistration;
use App\Http\Resources\Registrations\LinkedRegistration;
use App\Http\Resources\Registrations\RegistrationRestsOn;
use App\Models\Registrations\Registration;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Support\Registrations\LinkedSeat;
use App\Support\Registrations\RestingOn;
use App\Support\Registrations\SessionSeat;
use App\Support\Sessions\SessionRuleSet;

/**
 * What a registration rests on and which registrations are linked to it, as the API gives them
 * (CERT-5, EVT-7): each registration by its id with its session's id and title, the earlier
 * one it rests on with the day it ends and a linked one with the day it starts, where
 * the organization is.
 */
final readonly class OnItsWayResources
{
    /**
     * @param  SessionRules  $rules  Each session's title, a class's its program's name.
     * @param  SessionDays  $days  The day a moment falls on where the organization is.
     * @param  CertificationsOnTheWay  $onItsWay  What each registration rests on, and which are linked to it.
     */
    public function __construct(
        private SessionRules $rules,
        private SessionDays $days,
        private CertificationsOnTheWay $onItsWay,
    ) {}

    /**
     * What each of some registrations rests on and which registrations are linked to it, as the API gives
     * them: for a whole page in a fixed number of statements, however many of them rest on another.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, array{restsOn: list<RegistrationRestsOn>, linked: list<LinkedRegistration>}> By the
     *                                                                                                 registration's row key, every one given.
     */
    public function ofEach(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $found = $this->onItsWay->restsOnAndLinked($registrations);
        $seats = array_merge(
            array_map(static fn (RestingOn $resting): SessionSeat => $resting->earlier, array_merge([], ...array_values($found['restsOn']))),
            array_map(static fn (LinkedSeat $linked): SessionSeat => $linked->seat, array_merge([], ...array_values($found['linked']))),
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
        return $this->restsOnWith($restsOn, $this->titles(array_map(static fn (RestingOn $resting): SessionSeat => $resting->earlier, $restsOn)));
    }

    /**
     * What a registration rests on, in the order given, with its sessions' titles read already.
     *
     * @param  list<RestingOn>  $restsOn  What it rests on.
     * @param  array<int, string>  $titles  The titles of the sessions, by the session's row key.
     * @return list<RegistrationRestsOn>
     */
    private function restsOnWith(array $restsOn, array $titles): array
    {
        return array_map(fn (RestingOn $resting): RegistrationRestsOn => new RegistrationRestsOn(
            Reference::of($resting->certification),
            new EarlierRegistration(
                $resting->earlier->registration->publicId(),
                Reference::byId($resting->earlier->session->publicId(), $titles[$resting->earlier->session->id]),
                $this->days->dayOf($resting->earlier->end),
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
        return $this->linkedWith($linked, $this->titles(array_map(static fn (LinkedSeat $one): SessionSeat => $one->seat, $linked)));
    }

    /**
     * The registrations linked to a registration, in the order given, with their sessions' titles read
     * already.
     *
     * @param  list<LinkedSeat>  $linked  Their seats, each with how it is linked.
     * @param  array<int, string>  $titles  The titles of the sessions, by the session's row key.
     * @return list<LinkedRegistration>
     */
    private function linkedWith(array $linked, array $titles): array
    {
        return array_map(fn (LinkedSeat $one): LinkedRegistration => new LinkedRegistration(
            $one->seat->registration->publicId(),
            Reference::byId($one->seat->session->publicId(), $titles[$one->seat->session->id]),
            $this->days->dayOf($one->seat->start),
            $one->link,
        ), $linked);
    }

    /**
     * The registrations linked to a registration, as a refusal of its cancel carries them.
     *
     * @param  list<LinkedSeat>  $linked  Their seats, each with how it is linked.
     * @return list<array{id: string, sessionId: string, sessionTitle: string, startsOn: string, link: string}>
     */
    public function linkedFields(array $linked): array
    {
        return array_map(static fn (LinkedRegistration $one): array => [
            'id' => $one->id->value,
            'sessionId' => $one->session->id->value,
            'sessionTitle' => $one->session->name,
            'startsOn' => $one->startsOn,
            'link' => $one->link->value,
        ], $this->linked($linked));
    }

    /**
     * The titles of the seats' sessions.
     *
     * @param  list<SessionSeat>  $seats  The seats.
     * @return array<int, string> By the session's row key.
     */
    private function titles(array $seats): array
    {
        $sessions = [];
        foreach ($seats as $seat) {
            $sessions[$seat->session->id] = $seat->session;
        }

        return $sessions === [] ? [] : array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of(array_values($sessions)));
    }
}
