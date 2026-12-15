<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\Teaching;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Programs\RosterScope;
use App\Models\People\Person;
use App\Services\Certifications\CertificationStatuses;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\StatusCandidates;
use App\Support\Programs\StudentSet;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Whom a program's instructors see (docs/design.md EVT-1, PRM-15), the one rule of {@see ProgramStudents}:
 * the people registered for the classes an instructor teaches now, by a registration that holds a seat
 * (awaiting payment or confirmed), never one canceled, which the roster may still list for its own facts;
 * and, for a program not retired whose roster scope is `notCompleted` and that grants a certification not
 * deleted, whose list of instructors the instructor is
 * on, every member in good standing, or pending only because their paid first term waits for a program (MEM-24),
 * who lacks, counting now, one of the certifications it grants. A holding counts as the doors count one: not
 * revoked, with a grant, current or due for renewal. Standing is the memberships part's answer, worked out when
 * asked; good and such a wait alone count, never grace. Of those not registered, only the people good standing
 * could hold for ({@see StatusCandidates}), whose spans with no end take in a first term that waits, are
 * candidates, so a list asks standing of no more than they.
 *
 * It asks nothing of who may see whom: it reads the records and nothing of a caller, so the permission
 * function asks it with no cycle between them.
 */
final readonly class ProgramStudentSets implements ProgramStudents
{
    /**
     * @param  ConnectionResolverInterface  $connections  The queries. Its default connection is asked at each use.
     * @param  Teaching  $teaching  The classes an instructor teaches now.
     * @param  ProgramInstructorList  $instructors  The programs on whose list of instructors a person is.
     * @param  MembershipStatuses  $statuses  Who is in good standing now.
     * @param  CertificationStatuses  $certificationStatuses  Which holdings count.
     * @param  MembershipDays  $days  The organization's today, for which holdings count.
     * @param  RosterScopeColumn  $scopeColumn  Whether a program keeps its roster scope yet.
     * @param  StatusCandidates  $statusCandidates  The people good standing could hold for.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Teaching $teaching,
        private ProgramInstructorList $instructors,
        private MembershipStatuses $statuses,
        private CertificationStatuses $certificationStatuses,
        private MembershipDays $days,
        private RosterScopeColumn $scopeColumn,
        private StatusCandidates $statusCandidates,
    ) {}

    /**
     * The students of an instructor: the candidates are those registered and those not completed, and a
     * candidate who is not registered is kept only in good standing.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  ?int  $programKey  The program; null for every program.
     */
    #[\Override]
    public function getStudents(int $instructorKey, ?int $programKey = null): StudentSet
    {
        $registered = $this->connections->connection()->table('registrations')->select('registrations.person_id')
            ->whereNull('registrations.canceled_at')
            ->whereIn('registrations.session_id', $this->teaching->queryClassesTaughtNow($instructorKey, $programKey));
        $listed = $this->instructors->listPrograms($instructorKey);

        return $this->set($registered, $this->notCompletedPrograms($programKey === null ? $listed : array_values(array_intersect($listed, [$programKey]))));
    }

    /**
     * Which of some people are an instructor's students.
     *
     * @param  int  $instructorKey  The instructor's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  ?int  $programKey  The program; null for every program.
     * @return list<int>
     */
    #[\Override]
    public function listStudents(int $instructorKey, array $personKeys, ?int $programKey = null): array
    {
        if ($personKeys === []) {
            return [];
        }
        $set = $this->getStudents($instructorKey, $programKey);
        $people = array_values(Person::query()->whereIn('id', array_values(array_unique($personKeys)))->whereIn('id', $set->candidates)->orderBy('id')->get()->all());

        return array_map(static fn (Person $person): int => $person->id, $set->kept($people));
    }

    /**
     * The people registered for a session of a program: every registration of a session of it that is not canceled.
     *
     * @param  int  $programKey  The program.
     */
    #[\Override]
    public function queryRegistered(int $programKey): QueryBuilder
    {
        return $this->connections->connection()->table('registrations')->select('registrations.person_id')
            ->whereNull('registrations.canceled_at')
            ->whereIn('registrations.session_id', $this->connections->connection()->table('sessions')->select('sessions.id')->where('sessions.program_id', $programKey));
    }

    /**
     * The people who hold every certification a program grants, counting now.
     *
     * @param  int  $programKey  The program.
     */
    #[\Override]
    public function queryCompleted(int $programKey): QueryBuilder
    {
        $query = $this->connections->connection()->table('people', 'student')->select('student.id');

        return $this->grantsAny($programKey) ? $query->whereNotExists($this->lacking([$programKey])) : $query->whereRaw('false');
    }

    /**
     * Which of some people hold every certification a program grants, counting now.
     *
     * @param  int  $programKey  The program.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, bool>
     */
    #[\Override]
    public function listCompleted(int $programKey, array $personKeys): array
    {
        $done = $personKeys === [] ? [] : array_flip(array_map(intval(...), $this->queryCompleted($programKey)->whereIn('student.id', $personKeys)->pluck('student.id')->all()));
        $answers = [];
        foreach ($personKeys as $key) {
            $answers[$key] = isset($done[$key]);
        }

        return $answers;
    }

    /**
     * A set of the people registered, with the members not completed of some programs.
     *
     * @param  QueryBuilder  $registered  The people registered (`registrations.person_id`).
     * @param  list<int>  $programs  The programs whose members not completed are in it, each `notCompleted` and granting a certification.
     */
    private function set(QueryBuilder $registered, array $programs): StudentSet
    {
        $candidates = $this->connections->connection()->table('people', 'student')->select('student.id')->where(function (QueryBuilder $in) use ($registered, $programs): void {
            $in->whereIn('student.id', $registered);
            if ($programs !== []) {
                $in->orWhere(fn (QueryBuilder $waiting): QueryBuilder => $waiting
                    ->whereIn('student.id', $this->statusCandidates->people(MembershipStatus::Good, $this->days->now())->select('id'))
                    ->whereExists($this->lacking($programs)));
            }
        });
        if ($programs === []) {
            return new StudentSet($candidates);
        }

        return new StudentSet($candidates, function (array $people) use ($registered): array {
            /** @var list<Person> $people */
            $keys = array_map(static fn (Person $person): int => $person->id, $people);
            $onRoster = array_flip(array_map(intval(...), (clone $registered)->whereIn('registrations.person_id', $keys)->distinct()->pluck('registrations.person_id')->all()));
            $others = array_values(array_filter($people, static fn (Person $person): bool => ! isset($onRoster[$person->id])));
            $statuses = $others === [] ? [] : $this->statuses->getPersonStatusesNow($others);

            // A member whose paid first term waits for a program is a member for classes (EVT-1, MEM-24).
            return array_values(array_filter($people, static fn (Person $person): bool => isset($onRoster[$person->id]) || (isset($statuses[$person->id]) && ($statuses[$person->id]->status === MembershipStatus::Good || $statuses[$person->id]->firstTermWaits))));
        });
    }

    /**
     * Of some programs, those not retired whose roster scope is `notCompleted` and that grant a certification
     * not deleted, in one statement; none while the migration that keeps the scope is pending.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return list<int>
     */
    private function notCompletedPrograms(array $programKeys): array
    {
        if ($programKeys === [] || ! $this->scopeColumn->isThere()) {
            return [];
        }

        return array_values(array_map(intval(...), $this->connections->connection()->table('programs')->whereIn('programs.id', $programKeys)
            ->where('programs.roster_scope', RosterScope::NotCompleted->value)
            // A retired program reads as `registered`, as one that grants nothing does.
            ->whereNull('programs.retired_at')
            ->whereExists(fn (QueryBuilder $granted): QueryBuilder => $granted->selectRaw('1')->from('certifications')->whereColumn('certifications.program_id', 'programs.id')->whereNull('certifications.retired_at'))
            ->pluck('programs.id')->all()));
    }

    /**
     * Whether a program grants a certification not deleted.
     *
     * @param  int  $programKey  The program.
     */
    private function grantsAny(int $programKey): bool
    {
        return $this->connections->connection()->table('certifications')->where('program_id', $programKey)->whereNull('retired_at')->exists();
    }

    /**
     * A certification one of some programs grants that the person `student` does not hold counting today:
     * a condition on a query of `people` as `student`.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     */
    private function lacking(array $programKeys): \Closure
    {
        [$condition, $bindings] = $this->certificationStatuses->countingCondition($this->days->today());

        return static function (QueryBuilder $lacking) use ($programKeys, $condition, $bindings): void {
            $lacking->selectRaw('1')->from('certifications', 'granted')->whereIn('granted.program_id', $programKeys)->whereNull('granted.retired_at')
                ->whereNotExists(static function (QueryBuilder $held) use ($condition, $bindings): void {
                    $held->selectRaw('1')->from('certification_holdings')
                        ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
                        ->whereColumn('certification_holdings.person_id', 'student.id')
                        ->whereColumn('certification_holdings.certification_id', 'granted.id')
                        ->whereExists(static fn (QueryBuilder $grants): QueryBuilder => $grants->selectRaw('1')->from('certification_grants')->whereColumn('certification_grants.certification_holding_id', 'certification_holdings.id'))
                        ->whereRaw($condition, $bindings);
                });
        };
    }
}
