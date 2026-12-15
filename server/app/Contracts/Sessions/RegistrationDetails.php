<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Sessions\RegistrationDetail;
use App\Support\Sessions\RegistrationOther;

/**
 * What sessions are to one person, as the calendar asks it of the registrations part (docs/design.md EVT-3,
 * EVT-12, POR-8): whether the person holds a registration for each, where it stands, and whether they may
 * register now, with what is missing in the server's own words. It writes nothing, and the calendar reaches
 * registrations through it alone.
 */
interface RegistrationDetails
{
    /** The most other people named. */
    public const int MOST_OTHERS = 25;

    /**
     * What each session is to the person.
     *
     * @param  Person  $person  The person, the caller of the calendar.
     * @param  list<Session>  $sessions  The sessions.
     * @param  Caller  $caller  The call, for which each registration held is built as its read builds it.
     * @return array<int, RegistrationDetail> By the sessions' row keys, every session given among them.
     */
    public function listForPerson(Person $person, array $sessions, Caller $caller): array;

    /**
     * The sessions a person holds a registration for that is not canceled, for the calendar's filter of the
     * caller's own.
     *
     * @param  Person  $person  The person.
     * @return list<int> The sessions' row keys, each once.
     */
    public function listRegisteredSessionKeys(Person $person): array;

    /**
     * Until when the seats open at each session are for the people on its waiting list alone, where its
     * waiting list tells everyone (EVT-31).
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, \DateTimeImmutable> By the sessions' row keys; a session whose seats are open to anyone, or that has none open, is left out.
     */
    public function getWaitlistReservedUntilBySession(array $sessions): array;

    /**
     * The other people the person may register for a session, as the permission to register is given them
     * through a relationship read now (PRM-15): adults first, then by name, at most
     * {@see self::MOST_OTHERS}, each with whether the checks of registering, asked of them alone, would
     * pass now, and, with a walk-in code, with what the code lifts. Empty for a person who may
     * register nobody else. Read in a fixed number of statements however many there are.
     *
     * @param  Person  $person  The person, the caller.
     * @param  Session  $session  The session.
     * @param  bool  $walkIn  Whether the checks are asked with what a walk-in code lifts (EVT-40).
     * @return list<RegistrationOther>
     */
    public function listOthers(Person $person, Session $session, bool $walkIn = false): array;
}
