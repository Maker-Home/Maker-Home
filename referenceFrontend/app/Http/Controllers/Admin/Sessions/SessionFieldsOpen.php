<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\Session;
use App\ApiClient\SessionState;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Services\Admin\CurrentPerson;

/**
 * Which groups of a session's page are open to the person, the one place the page and its Save both ask,
 * so a group drawn disabled is never read from what is posted, and a change of one posted anyway by a
 * person known not to be allowed it is answered as its disabled controls would be, before anything is sent.
 *
 * `own` is the session's own fields, its times and location, how it repeats, its access and where it is
 * posted, for a person who may change the session; `pay` a class's Instructor pay, for one who may set it,
 * as the group says; `links` its links, where the session's answer says the person may set them. A
 * canceled session opens nothing. A published session's times, areas and location are open only to a person
 * who may also move it ({@see move()}).
 */
final readonly class SessionFieldsOpen
{
    /**
     * @param  CurrentPerson  $person  What the person may call.
     */
    public function __construct(
        private CurrentPerson $person,
    ) {}

    /**
     * Every group of the page, as it is drawn for this session.
     *
     * @param  Session  $session  The session, as readSession answered it.
     * @param  ?array{whyOff: ?string}  $pay  A class's group Instructor pay; null where it is not drawn.
     * @return array{own: bool, pay: bool, links: bool}
     */
    public function of(Session $session, ?array $pay): array
    {
        if ($session->state === SessionState::Canceled) {
            return ['own' => false, 'pay' => false, 'links' => false];
        }

        return [
            'own' => $this->own(),
            'pay' => InstructorPayGroup::mayChange($pay) && $this->pay(),
            'links' => self::links($session),
        ];
    }

    /**
     * Whether the session's own fields, its times, location, access, posting and picture are open.
     */
    public function own(): bool
    {
        return $this->person->mayCall('changeSession');
    }

    /**
     * Whether the person may move a published session, its times, areas and location.
     */
    public function move(): bool
    {
        return $this->person->mayCall('moveSession');
    }

    /**
     * Whether a class's Instructor pay may be set by the person.
     */
    public function pay(): bool
    {
        return $this->person->mayCall('setSessionPayArrangement');
    }

    /**
     * Whether the person is known not to be allowed to change the session's own fields, its times, location,
     * access, posting and picture: a Save that sends a change of them anyway is answered as their disabled
     * controls would be.
     */
    public function ownKnownNotPermitted(): bool
    {
        return $this->person->knownNotPermitted('changeSession');
    }

    /**
     * Whether the person is known not to be allowed to move a published session: a Save that sends a change of
     * its times, areas or location anyway is answered as their disabled controls would be.
     */
    public function moveKnownNotPermitted(): bool
    {
        return $this->person->knownNotPermitted('moveSession');
    }

    /**
     * Whether the person is known not to be allowed to set a class's Instructor pay.
     */
    public function payKnownNotPermitted(): bool
    {
        return $this->person->knownNotPermitted('setSessionPayArrangement');
    }

    /**
     * Whether the session's links are open, as its answer says.
     *
     * @param  Session  $session  The session, as readSession answered it.
     */
    public static function links(Session $session): bool
    {
        return $session->state !== SessionState::Canceled && $session->yours?->maySetLinks === true;
    }
}
