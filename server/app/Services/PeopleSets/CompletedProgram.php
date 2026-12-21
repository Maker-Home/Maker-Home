<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Registrations\ProgramCompletionReader;
use Psr\Clock\ClockInterface;

/**
 * The people who completed one program (docs/design.md SLK-12, EVT-10, MSG-3): a person whose completion of a
 * class of it took effect and whose mark of completion stands, as the registrations part records it. The
 * person registered is in it, never whoever paid, and no guardian: the set says who completed. An admin who
 * clears the mark after the attendance was submitted takes the person off it, and a channel that follows the
 * set removes nobody: the set only grows ({@see PeopleSetKey::isGrowOnly()}). It is chosen with a program on
 * record that is not retired, and a program not on record holds nobody.
 */
final readonly class CompletedProgram implements PeopleSetOfRecords
{
    /**
     * @param  ProgramCompletionReader  $completions  Who completed a program by a moment.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ProgramCompletionReader $completions,
        private ClockInterface $clock,
    ) {}

    /**
     * The set of a program's completers.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::CompletedProgram;
    }

    /**
     * Whether the person's completion of a session of the program had taken effect by the moment, with its
     * mark standing now.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The program's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $program = $this->program($recordId);

        return $program !== null && $this->completions->completedBy($program->id, $at, [$person->id]) !== [];
    }

    /**
     * Which of some programs the person is in the set of completers of at the moment, as {@see contains()} answers
     * it for one: the programs read in one statement and those they completed in one more.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The programs' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        $ids = $recordIds === [] ? [] : array_map(strval(...), Program::query()->whereIn('public_id', $recordIds)->pluck('public_id', 'id')->all());

        return array_map(static fn (int $programKey): string => $ids[$programKey], $this->completions->programsCompletedBy($person->id, array_keys($ids), $at));
    }

    /**
     * The set is chosen with a program that is on record and not retired.
     *
     * @param  ?string  $recordId  The program's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        $program = $this->program($recordId);

        return $program !== null && $program->retired_at === null;
    }

    /**
     * Everyone who completed the program by now, each once.
     *
     * @param  ?string  $recordId  The program's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $program = $this->program($recordId);
        if ($program === null) {
            return [];
        }
        $keys = $this->completions->completedBy($program->id, \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($keys === []) {
            return [];
        }

        return array_values(Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The names of the programs some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The programs' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Program::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * The program a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The program's public id.
     */
    private function program(?string $recordId): ?Program
    {
        return $recordId === null ? null : Program::query()->where('public_id', $recordId)->first();
    }
}
