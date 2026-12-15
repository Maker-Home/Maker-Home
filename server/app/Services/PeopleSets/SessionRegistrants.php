<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationReader;
use App\Services\Sessions\SessionRules;
use Psr\Clock\ClockInterface;

/**
 * The people registered for one session (docs/design.md MSG-3, EVT-3, AGE-8): a person whose registration
 * for it is confirmed and not canceled, as the registrations part says who is registered, a seat canceled
 * for a refund among the canceled. The person registered is in it, never whoever paid for the seat. A
 * person registered who is under 18 is reached as every notice about a person under 18 is: they and each
 * of their guardians of today, so their guardians are in it too. It is chosen with a session on record that
 * is not canceled, and a session not on record holds nobody. From the moment its session is canceled (EVT-8) it
 * holds nobody, by the session's own state, whatever the registrations say while the cancel's job runs; a look
 * back at a moment before the cancel answers who was registered then.
 */
final readonly class SessionRegistrants implements PeopleSetOfRecords
{
    /**
     * @param  RegistrationReader  $registrations  Who is registered, now or at a moment.
     * @param  GuardianshipRepository  $guardianships  The guardians of today of a person under 18.
     * @param  SessionRules  $rules  A session's title.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private RegistrationReader $registrations,
        private GuardianshipRepository $guardianships,
        private SessionRules $rules,
        private ClockInterface $clock,
    ) {}

    /**
     * The set of a session's registrants.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::SessionRegistrants;
    }

    /**
     * Whether the person was registered for the session at the moment, or is a guardian of today of a person
     * under 18 who was; never at or after the moment the session was canceled.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The session's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $session = $this->event($recordId);
        if ($session === null || ($session->canceled_at !== null && $session->canceled_at <= $at)) {
            return false;
        }
        if ($this->registrations->registeredAt($session->id, $at, [$person->id]) !== []) {
            return true;
        }
        $children = array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person));

        return $this->registrations->registeredAt($session->id, $at, $children) !== [];
    }

    /**
     * Which of some sessions the person was registered for at the moment, or is a guardian of today of a person under
     * 18 who was, as {@see contains()} answers it for one: the sessions read in one statement, the person's
     * registrations in one more, and their children's in two more where any session is left.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The sessions' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        $open = [];
        foreach ($recordIds === [] ? [] : Session::query()->whereIn('public_id', $recordIds)->get(['id', 'public_id', 'canceled_at']) as $session) {
            if ($session->canceled_at === null || $session->canceled_at > $at) {
                $open[$session->id] = $session->public_id;
            }
        }
        if ($open === []) {
            return [];
        }
        $held = $this->registrations->sessionsRegisteredForAt([$person->id], array_keys($open), $at);
        $left = array_values(array_diff(array_keys($open), $held));
        if ($left !== []) {
            $children = array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person));
            $held = [...$held, ...$this->registrations->sessionsRegisteredForAt($children, $left, $at)];
        }

        return array_values(array_map(static fn (int $key): string => $open[$key], array_unique($held)));
    }

    /**
     * The set is chosen with a session that is on record and not canceled.
     *
     * @param  ?string  $recordId  The session's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        $session = $this->event($recordId);

        return $session !== null && $session->canceled_at === null;
    }

    /**
     * Everyone registered for the session now, then the guardians of those under 18, each once, in a fixed
     * number of statements; nobody once the session is canceled.
     *
     * @param  ?string  $recordId  The session's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $session = $this->event($recordId);
        if ($session === null || $session->canceled_at !== null) {
            return [];
        }
        $keys = $this->registrations->registeredAt($session->id, \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get() as $person) {
            $people[$person->id] = $person;
        }
        foreach ($this->guardianships->getGuardiansByPerson(array_values($people)) as $guardians) {
            foreach ($guardians as $guardian) {
                $people[$guardian->id] ??= $guardian;
            }
        }

        return array_values($people);
    }

    /**
     * The titles of the sessions some ids name, in a fixed number of statements.
     *
     * @param  list<string>  $recordIds  The sessions' public ids.
     * @return array<string, string> The title, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }
        $sessions = array_values(Session::query()->whereIn('public_id', $recordIds)->orderBy('id')->get()->all());
        $rules = $this->rules->of($sessions);
        $titles = [];
        foreach ($sessions as $session) {
            if (isset($rules[$session->id])) {
                $titles[$session->public_id] = $rules[$session->id]->title;
            }
        }

        return $titles;
    }

    /**
     * The session a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The session's public id.
     */
    private function event(?string $recordId): ?Session
    {
        return $recordId === null ? null : Session::query()->where('public_id', $recordId)->first();
    }
}
