<?php

declare(strict_types=1);

namespace Tests\Support\Sessions;

use App\Contracts\Sessions\RegistrationDetails;
use App\Enums\Sessions\RegistrationState;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Api\Caller;
use App\Support\Sessions\RegistrationDetail;
use App\Support\Sessions\RegistrationOther;

/**
 * What sessions are to one person, as a test sets it ({@see RegistrationDetails}): each fact a test gives with
 * {@see set()}, by the session and the person; a session it gave none for is one the person holds no
 * registration for and may register for.
 */
final class FakeRegistrationDetails implements RegistrationDetails
{
    /** @var array<string, RegistrationDetail> By the person's row key and the session's, joined by a colon. */
    private array $details = [];

    /**
     * Set what one session is to one person.
     *
     * @param  Person  $person  The person.
     * @param  Session  $session  The session.
     * @param  RegistrationDetail  $detail  What it is to them.
     */
    public function set(Person $person, Session $session, RegistrationDetail $detail): RegistrationDetail
    {
        $this->details[$person->id.':'.$session->id] = $detail;

        return $detail;
    }

    /**
     * What each session is to the person, as set.
     *
     * @param  Person  $person  The person.
     * @param  list<Session>  $sessions  The sessions.
     * @param  Caller  $caller  The call, which the facts set do not depend on.
     * @return array<int, RegistrationDetail> By the sessions' row keys.
     */
    #[\Override]
    public function listForPerson(Person $person, array $sessions, Caller $caller): array
    {
        $details = [];
        foreach ($sessions as $session) {
            $details[$session->id] = $this->details[$person->id.':'.$session->id] ?? new RegistrationDetail(null, true, null);
        }

        return $details;
    }

    /**
     * The sessions a test set a registration for, for the person.
     *
     * @param  Person  $person  The person.
     * @return list<int> The sessions' row keys.
     */
    #[\Override]
    public function listRegisteredSessionKeys(Person $person): array
    {
        $keys = [];
        foreach ($this->details as $joined => $detail) {
            [$personKey, $sessionKey] = array_map('intval', explode(':', $joined));
            if ($personKey === $person->id && $detail->registration !== null && $detail->registration->state !== RegistrationState::Canceled) {
                $keys[] = $sessionKey;
            }
        }

        return $keys;
    }

    /**
     * No session's seats are for its waiting list alone.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, \DateTimeImmutable> None.
     */
    #[\Override]
    public function getWaitlistReservedUntilBySession(array $sessions): array
    {
        return [];
    }

    /**
     * Nobody else is registered by the person.
     *
     * @param  Person  $person  The person.
     * @param  Session  $session  The session.
     * @param  bool  $walkIn  Whether a code's lifts are asked.
     * @return list<RegistrationOther> None.
     */
    #[\Override]
    public function listOthers(Person $person, Session $session, bool $walkIn = false): array
    {
        return [];
    }
}
