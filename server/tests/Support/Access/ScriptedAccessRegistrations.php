<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessRegistrations;
use App\Models\People\Person;
use App\Support\Access\RegistrationAccess;
use App\Support\PublicId;

/**
 * Registrations for a unit test of the decider: a class pass's registration and a person's registrations
 * near a moment are what the test said, and each question is kept. The two reads of an event's access
 * record answer what the test said as well.
 */
final class ScriptedAccessRegistrations implements AccessRegistrations
{
    /** @var array<int, RegistrationAccess> The registration of each pass, by the pass's row key. */
    public array $passes = [];

    /** @var list<RegistrationAccess> The registrations every person holds near any moment. */
    public array $confirmed = [];

    /** @var list<int> The passes of every event, by row key. */
    public array $eventPasses = [];

    /** @var array<int, PublicId> The registration of each pass, by its id. */
    public array $registrationIds = [];

    /** @var list<string> Each question asked, by its method's name, in order. */
    public array $asked = [];

    /**
     * The registration a pass is for: what the test said.
     *
     * @param  int  $classPassKey  The pass's row key.
     */
    #[\Override]
    public function findByClassPass(int $classPassKey): ?RegistrationAccess
    {
        $this->asked[] = 'ofClassPass';

        return $this->passes[$classPassKey] ?? null;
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
     * The passes of an event: what the test said.
     *
     * @param  int  $eventKey  The event's row key.
     * @return list<int>
     */
    #[\Override]
    public function listClassPassKeys(int $eventKey): array
    {
        $this->asked[] = 'classPassKeysOfEvent';

        return $this->eventPasses;
    }

    /**
     * The registration of each pass asked for: what the test said.
     *
     * @param  list<int>  $classPassKeys  The passes' row keys.
     * @return array<int, PublicId>
     */
    #[\Override]
    public function getRegistrationIdsByClassPass(array $classPassKeys): array
    {
        $this->asked[] = 'registrationIdsOf';

        return array_intersect_key($this->registrationIds, array_flip($classPassKeys));
    }
}
