<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessRegistrations;
use App\Models\People\Person;
use App\Support\Access\RegistrationAccess;
use App\Support\PublicId;

/**
 * Registrations for a unit test of the decider: a session pass's registration and a person's registrations
 * near a moment are what the test said, and each question is kept. The two reads of a session's access
 * record answer what the test said as well.
 */
final class ScriptedAccessRegistrations implements AccessRegistrations
{
    /** @var array<int, RegistrationAccess> The registration of each pass, by the pass's row key. */
    public array $passes = [];

    /** @var list<RegistrationAccess> The registrations every person holds near any moment. */
    public array $confirmed = [];

    /** @var list<int> The passes of every session, by row key. */
    public array $sessionPasses = [];

    /** @var array<int, PublicId> The registration of each pass, by its id. */
    public array $registrationIds = [];

    /** @var list<string> Each question asked, by its method's name, in order. */
    public array $asked = [];

    /**
     * The registration a pass is for: what the test said.
     *
     * @param  int  $sessionPassKey  The pass's row key.
     */
    #[\Override]
    public function findBySessionPass(int $sessionPassKey): ?RegistrationAccess
    {
        $this->asked[] = 'ofSessionPass';

        return $this->passes[$sessionPassKey] ?? null;
    }

    /**
     * A person's registrations near a moment: what the test said, whoever and whenever.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<RegistrationAccess>
     */
    #[\Override]
    public function listConfirmed(Person $person, \DateTimeImmutable $at): array
    {
        $this->asked[] = 'confirmedAround';

        return $this->confirmed;
    }

    /**
     * The passes of a session: what the test said.
     *
     * @param  int  $sessionKey  The session's row key.
     * @return list<int>
     */
    #[\Override]
    public function listSessionPassKeys(int $sessionKey): array
    {
        $this->asked[] = 'sessionPassKeysOfSession';

        return $this->sessionPasses;
    }

    /**
     * The registration of each pass asked for: what the test said.
     *
     * @param  list<int>  $sessionPassKeys  The passes' row keys.
     * @return array<int, PublicId>
     */
    #[\Override]
    public function getRegistrationIdsBySessionPass(array $sessionPassKeys): array
    {
        $this->asked[] = 'registrationIdsOf';

        return array_intersect_key($this->registrationIds, array_flip($sessionPassKeys));
    }
}
