<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Sessions\ProgramInstructorList;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationStatuses;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who is on a program's list of instructors, as the events part asks it when a session's instructors are set,
 * the permission function asks it for the relationship `programInstructor`, and the read of who is calling
 * and the form that schedules a class ask which programs a person teaches (docs/design.md CERT-11, EVT-11):
 * a person who holds the certification the program names for its teachers, current or due for renewal, read
 * from their holdings each time (CERT-6, P6). Of them, those with a row in `program_active_instructors`
 * are active, and are the ones told that the program needs a teacher; how many are active is the one rule
 * a program needs more instructors by (EVT-41). The list of programs is narrowed to those a person is on the
 * list of, and a program's answer reads whether the caller is on its list and active. It asks nothing
 * of a caller, so the permission function, which asks the events part who teaches, is not among what it
 * needs.
 */
final readonly class ProgramInstructorCheck implements ProgramInstructorList
{
    /** How a moment is written to compare with a program's, to the microsecond and with its zone. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  CertificationHoldings  $holdings  Which certifications a person holds that count, and today.
     * @param  CertificationStatuses  $statuses  The rule of a holding that counts, as a condition of a query.
     * @param  ConnectionResolverInterface  $connections  The programs a person teaches, read in one statement. Its default connection is asked at each call.
     * @param  ProgramActiveInstructorsTable  $table  Whether who is active for each program is kept yet.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private CertificationStatuses $statuses,
        private ConnectionResolverInterface $connections,
        private ProgramActiveInstructorsTable $table,
    ) {}

    /**
     * Which of some people are on a program's list.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    #[\Override]
    public function listInstructors(int $programKey, array $personKeys): array
    {
        $certificationKey = Program::query()->whereKey($programKey)->value('instructor_certification_id');
        if ($certificationKey === null || $personKeys === []) {
            return [];
        }
        $on = [];
        foreach (Person::query()->whereKey(array_values(array_unique($personKeys)))->orderBy('id')->get()->all() as $person) {
            if ($this->holdings->countingOf($person, [(int) $certificationKey]) !== []) {
                $on[] = $person->id;
            }
        }

        return $on;
    }

    /**
     * Of some certifications, those a program names as its instructor certification, retired programs
     * included (CERT-11), in one statement.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return list<int> Their row keys, in ascending order.
     */
    public function instructorCertificationKeys(array $certificationKeys): array
    {
        if ($certificationKeys === []) {
            return [];
        }

        return array_values(array_map(intval(...), Program::query()->whereIn('instructor_certification_id', array_values(array_unique($certificationKeys)))
            ->distinct()->orderBy('instructor_certification_id')->pluck('instructor_certification_id')->all()));
    }

    /**
     * The people on a program's list who are active for it. While the migration that adds who is active is
     * pending, everyone on the list.
     *
     * @param  int  $programKey  The program's row key.
     * @return list<int>
     */
    #[\Override]
    public function listActiveInstructors(int $programKey): array
    {
        $query = $this->active($this->connections->connection()->table('programs')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'programs.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('programs.id', $programKey));

        return array_values(array_unique(array_map(intval(...), $query->orderBy('certification_holdings.id')->pluck('certification_holdings.person_id')->all())));
    }

    /**
     * How many people are active for the program of the row of `programs`, by the rule
     * {@see listActiveInstructors()} asks of one program, as a query that counts them, for a query of programs
     * to read beside each program or to filter by (EVT-41).
     */
    public function activeCount(): QueryBuilder
    {
        return $this->active($this->connections->connection()->table('certification_holdings')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certification_holdings.certification_id', 'programs.instructor_certification_id'))
            ->selectRaw('count(DISTINCT certification_holdings.person_id)');
    }

    /**
     * The programs, retired ones included, on whose list of instructors a person is today, by the rule
     * {@see listPrograms()} asks, each with whether they are active for it, found in one statement. While the
     * migration that adds who is active is pending, active for each.
     *
     * @param  int  $personKey  The person's row key.
     * @return array<int, bool> Whether they are active, by the programs' row keys.
     */
    public function listedOnWithActive(int $personKey): array
    {
        $query = $this->listing($personKey)->select('programs.id');
        if ($this->table->isThere()) {
            $query->selectRaw('EXISTS (SELECT 1 FROM program_active_instructors WHERE program_active_instructors.program_id = programs.id AND program_active_instructors.person_id = ?) AS active', [$personKey]);
        } else {
            $query->selectRaw('true AS active');
        }
        $listed = [];
        foreach ($query->distinct()->get()->all() as $row) {
            $listed[(int) $row->id] = (bool) $row->active;
        }

        return $listed;
    }

    /**
     * The programs a person may schedule a class of.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    #[\Override]
    public function listSchedulablePrograms(int $personKey): array
    {
        return array_values(array_map(intval(...), $this->taught($personKey)->orderBy('programs.name')->orderBy('programs.id')->pluck('programs.id')->all()));
    }

    /**
     * The programs on whose list the person is, retired ones included.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    #[\Override]
    public function listPrograms(int $personKey): array
    {
        return array_values(array_unique(array_map(intval(...), $this->listing($personKey)->pluck('programs.id')->all())));
    }

    /**
     * Narrow a query of programs to those on whose list of instructors a person is today, by the rule
     * {@see listPrograms()} asks, in the query itself so that its pages stay whole.
     *
     * @param  Builder<Program>  $programs  The query.
     * @param  int  $personKey  The person's row key.
     */
    public function narrowToListedOn(Builder $programs, int $personKey): void
    {
        $programs->whereIn('programs.id', $this->listing($personKey)->select('programs.id'));
    }

    /**
     * Whether the person may schedule a class of any program.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function hasSchedulableProgram(int $personKey): bool
    {
        return $this->taught($personKey)->exists();
    }

    /**
     * Everyone on the list of instructors of any program not retired, by the rule {@see listInstructors()}
     * asks of one program, written as one query of the people's row keys, for a query of people to keep to.
     */
    public function onAnyListNow(): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->statuses->countingCondition($today);

        return $this->connections->connection()->table('programs')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'programs.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereNull('programs.retired_at')
            ->whereRaw($counting, $countingBindings)
            ->select('certification_holdings.person_id');
    }

    /**
     * Whether a person was on the list of instructors of a program not retired at a moment: a holding of its
     * certification for teachers that counted then, as the certifications part says a holding counted at a
     * moment, of a program not retired by then.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function onAnyListAt(Person $person, \DateTimeImmutable $at): bool
    {
        $certificationKeys = array_values(array_unique(array_map(intval(...), Program::query()->whereNotNull('instructor_certification_id')
            ->where(static function (Builder $programs) use ($at): void {
                $programs->whereNull('retired_at')->orWhere('retired_at', '>', CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT));
            })->pluck('instructor_certification_id')->all())));

        return $this->holdings->countingAt($this->holdings->recordsOf([$person->id], $certificationKeys)[$person->id] ?? [], $at) !== [];
    }

    /**
     * The programs not retired whose certification for teachers the person holds today in a state that
     * counts, current or due for renewal, by the rule {@see listInstructors()} asks of one program
     * (CERT-6), written as one query.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function taught(int $personKey): QueryBuilder
    {
        return $this->listing($personKey)->whereNull('programs.retired_at');
    }

    /**
     * The programs, retired ones included, whose certification for teachers the person holds today in a
     * state that counts, by the rule {@see listInstructors()} asks of one program, written as one query.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function listing(int $personKey): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->statuses->countingCondition($today);

        return $this->connections->connection()->table('programs')
            ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'programs.instructor_certification_id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $personKey)
            ->whereRaw($counting, $countingBindings);
    }

    /**
     * Keep, of a query that reads `certification_holdings` joined to `certifications` and refers to a row
     * of `programs`, the holdings of people active for that program: a holding current or due for renewal
     * today, of a person with a row for the program in `program_active_instructors`. While the migration that
     * adds that table is pending, every such holding (CERT-11).
     *
     * @param  QueryBuilder  $holdings  The query.
     */
    private function active(QueryBuilder $holdings): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->statuses->countingCondition($today);
        $holdings->whereRaw($counting, $countingBindings);
        if ($this->table->isThere()) {
            $holdings->whereExists(static fn (QueryBuilder $row): QueryBuilder => $row->from('program_active_instructors')
                ->whereColumn('program_active_instructors.program_id', 'programs.id')
                ->whereColumn('program_active_instructors.person_id', 'certification_holdings.person_id'));
        }

        return $holdings;
    }
}
