<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetGrowth;
use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\ProgramChannelRemovalColumn;
use App\Services\Programs\ProgramInstructorCheck;
use App\Services\Registrations\ProgramCompletionReader;
use Psr\Clock\ClockInterface;

/**
 * The people who completed one program (docs/design.md SLK-12, EVT-10, MSG-3): a person whose completion of a
 * class of it took effect and whose mark of completion stands, as the registrations part records it. The
 * person registered is in it, never whoever paid, and no guardian: the set says who completed. An admin who
 * clears the mark after the attendance was submitted takes the person off it, and a channel that follows the
 * set removes nobody for that, since nobody cleared is among those who left it. Where the program grants a
 * certification, not deleted, that says it removes people from the program's channel, a completer who held
 * one and whose holding no longer counts (CERT-6: expired, lapsed or revoked), as the certifications part
 * reads it by {@see CertificationHoldings::countingAt()}, leaves it, and comes back once a holding counts
 * again. A completer who never held it is not touched, and an instructor of the program now stays, whatever
 * their own holding. Only those who left are removed from a channel that follows the set. It is chosen with
 * a program on record that is not retired, and a program not on record holds nobody.
 */
final readonly class CompletedProgram implements PeopleSetGrowth, PeopleSetOfRecords
{
    /**
     * @param  ProgramCompletionReader  $completions  Who completed a program by a moment.
     * @param  CertificationHoldings  $holdings  Whose holding of a certification counts at a moment.
     * @param  ProgramInstructorCheck  $instructors  Who is on a program's list of instructors now.
     * @param  ProgramChannelRemovalColumn  $removalColumn  Whether a certification says it removes people from its program's channel yet.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ProgramCompletionReader $completions,
        private CertificationHoldings $holdings,
        private ProgramInstructorCheck $instructors,
        private ProgramChannelRemovalColumn $removalColumn,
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
     * mark standing now, and they had not left the set then by a holding that stopped counting.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The program's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $program = $this->program($recordId);

        if ($program === null || $this->completions->completedBy($program->id, $at, [$person->id]) === []) {
            return false;
        }

        return $this->leftAmong($program, [$person->id], $at) === [];
    }

    /**
     * Which of some programs the person is in the set of completers of at the moment, as {@see contains()} answers
     * it for one: the programs read in one statement, those they completed in one more, and, where a certification of
     * one removes people, their holdings of those and the programs they teach in a fixed number more.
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
        $completed = $this->completions->programsCompletedBy($person->id, array_keys($ids), $at);
        $removing = $this->removing($completed);
        $records = $removing === [] ? [] : $this->holdings->recordsOf([$person->id], array_values(array_unique(array_merge(...array_values($removing)))))[$person->id] ?? [];
        $counting = $records === [] ? [] : $this->holdings->countingAt($records, $at);
        $listed = null;
        $holding = [];
        foreach ($completed as $programKey) {
            $held = [];
            foreach ($records as $record) {
                if (in_array($record->holding->certification_id, $removing[$programKey] ?? [], true)) {
                    foreach ($record->grants as $grant) {
                        if ($grant->granted_at->toDateTimeImmutable() <= $at) {
                            $held[] = $record->holding->certification_id;
                        }
                    }
                }
            }
            $left = array_diff(array_unique($held), $counting) !== [];
            if ($left) {
                $listed ??= $this->instructors->listPrograms($person->id);
                $left = ! in_array($programKey, $listed, true);
            }
            if (! $left) {
                $holding[] = $ids[$programKey];
            }
        }

        return $holding;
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
     * Everyone who completed the program by now and has not left the set, each once.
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
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $keys = $this->completions->completedBy($program->id, $now);
        if ($keys === []) {
            return [];
        }
        $keys = array_values(array_diff($keys, $this->leftAmong($program, $keys, $now)));
        if ($keys === []) {
            return [];
        }

        return array_values(Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The people who completed the program and have left the set now: they held a certification of it that
     * removes people, their holding no longer counts, and they are not an instructor of the program.
     *
     * @param  ?string  $recordId  The program's public id.
     * @return list<int> Their row keys, the lowest first.
     */
    #[\Override]
    public function listPeopleLeft(?string $recordId): array
    {
        $program = $this->program($recordId);
        if ($program === null) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return $this->leftAmong($program, $this->completions->completedBy($program->id, $now), $now);
    }

    /**
     * Whether the set of each program only grows: it does unless the program grants a certification, not
     * deleted, that removes people from its channel. A program not on record holds nobody, and so only grows.
     * In two statements.
     *
     * @param  list<string>  $recordIds  The programs' public ids.
     * @return array<string, bool> By the program's public id, each of those asked.
     */
    #[\Override]
    public function listGrowOnlyRecords(array $recordIds): array
    {
        $answers = array_fill_keys($recordIds, true);
        if ($recordIds === [] || ! $this->removalColumn->isThere()) {
            return $answers;
        }
        $programs = array_map(intval(...), Program::query()->whereIn('public_id', $recordIds)->pluck('id', 'public_id')->all());
        $removing = $this->removing(array_values($programs));
        foreach ($programs as $publicId => $key) {
            $answers[(string) $publicId] = ! isset($removing[$key]);
        }

        return $answers;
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
     * The certifications, not deleted, that some programs grant and that remove people from the program's
     * channel, in one statement; none before the migration that lets a certification say so has run.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<int>> The certifications' row keys, by the program's row key; a program with none is left out.
     */
    private function removing(array $programKeys): array
    {
        if ($programKeys === [] || ! $this->removalColumn->isThere()) {
            return [];
        }
        $removing = [];
        foreach (Certification::query()->whereIn('program_id', $programKeys)->where('removes_from_program_channel', true)->whereNull('retired_at')->orderBy('id')->get(['id', 'program_id']) as $certification) {
            $removing[(int) $certification->program_id][] = $certification->id;
        }

        return $removing;
    }

    /**
     * Of some people who completed a program, those who left the set at a moment: they had a grant of a
     * certification of the program that removes people by then, a holding of one of those no longer counted
     * then, and they are not on the program's list of instructors now.
     *
     * @param  Program  $program  The program.
     * @param  list<int>  $personKeys  The completers' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those who left, the lowest first.
     */
    private function leftAmong(Program $program, array $personKeys, \DateTimeImmutable $at): array
    {
        $removing = $this->removing([$program->id])[$program->id] ?? [];
        if ($removing === [] || $personKeys === []) {
            return [];
        }
        $left = [];
        foreach ($this->holdings->recordsOf($personKeys, $removing) as $personKey => $records) {
            $held = [];
            foreach ($records as $record) {
                foreach ($record->grants as $grant) {
                    if ($grant->granted_at->toDateTimeImmutable() <= $at) {
                        $held[] = $record->holding->certification_id;
                    }
                }
            }
            if (array_diff(array_unique($held), $this->holdings->countingAt($records, $at)) !== []) {
                $left[] = $personKey;
            }
        }
        if ($left === []) {
            return [];
        }
        sort($left);

        return array_values(array_diff($left, $this->instructors->listInstructors($program->id, $left)));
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
