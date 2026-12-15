<?php

declare(strict_types=1);

namespace App\Services\Tasks\Details;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Tasks\TaskRecordType;
use App\Http\Resources\Reference;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Support\PublicId;
use App\Support\Tasks\FirstTermDetails;
use App\Support\Tasks\TaskDetails;

/**
 * The tasks of the list Members without access yet (docs/design.md QUE-3, MEM-24): each person whose membership's
 * first term waited for the program its plan names and started at the limit on the first term's start, as a
 * correction recorded by `limitReached` says, who has not completed that program since, counting now. They leave
 * the list when they complete it, when the membership ends (its own standing is no longer good or in grace), and
 * when they are merged into another record. The fact holds since the moment the correction was recorded, and
 * the task names the day the term started. A person is one task, by their oldest such membership.
 *
 * Every read costs the same however many members there are: the corrections, their spans, the memberships, their
 * plans, the programs, the people, their completion of each program and the memberships' standings are each read
 * once for them all.
 */
final readonly class MembersWithoutAccessYet implements TaskListReader
{
    /**
     * @param  MembershipStatuses  $statuses  Whether a membership has ended.
     * @param  ProgramStudents  $students  Who has completed a program.
     * @param  MembershipDays  $days  The time now, and the day a term started.
     * @param  MembershipPlans  $plans  The plan each membership is on now.
     * @param  FirstTerms  $terms  The day a first term started.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private ProgramStudents $students,
        private MembershipDays $days,
        private MembershipPlans $plans,
        private FirstTerms $terms,
    ) {}

    /**
     * Every member whose first term started at the limit without the program.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(null);
    }

    /**
     * How many there are.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One person, while their first term's start at the limit stands without the program.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $person = Person::query()->where('public_id', $recordId->value)->first();

        return $person === null ? null : ($this->getDetails($person->id)[0] ?? null);
    }

    /**
     * The tasks, of every person or of one.
     *
     * @param  ?int  $personKey  The one person's row key; null for every person.
     * @return list<TaskDetails>
     */
    private function getDetails(?int $personKey): array
    {
        $corrections = [];
        foreach (MembershipPeriodCorrection::query()->where('recorded_by', PeriodSource::LimitReached)->orderBy('id')->get() as $correction) {
            $corrections[$correction->membership_period_id] ??= $correction;
        }
        if ($corrections === []) {
            return [];
        }
        $periods = MembershipPeriod::query()->whereIn('id', array_keys($corrections))->get()->keyBy('id');
        $byMembership = [];
        foreach ($periods as $period) {
            $byMembership[$period->membership_id] = $corrections[$period->id];
        }
        $query = Membership::query()->whereIn('id', array_keys($byMembership))->orderBy('id');
        if ($personKey !== null) {
            $query->where('person_id', $personKey);
        }
        $memberships = array_values($query->get()->all());
        if ($memberships === []) {
            return [];
        }
        $plans = $this->plans->plansOn($memberships, $this->days->today());
        $programs = Program::query()->whereIn('id', array_values(array_filter(array_map(static fn (Plan $plan): ?int => $plan->first_term_program_id, $plans), static fn (?int $key): bool => $key !== null)))->get()->keyBy('id');
        $people = Person::query()->whereIn('id', array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->person_id, $memberships))))->whereNull('merged_into_person_id')->get()->keyBy('id');
        $statuses = $this->statuses->getOwnStatusesAt($memberships, $this->days->now());
        $holders = [];
        foreach ($memberships as $membership) {
            $plan = $plans[$membership->id] ?? null;
            if ($plan instanceof Plan && $plan->first_term_program_id !== null) {
                $holders[$plan->first_term_program_id][] = $membership->person_id;
            }
        }
        $completed = [];
        foreach ($holders as $programKey => $personKeys) {
            $completed[$programKey] = $this->students->listCompleted($programKey, array_values(array_unique($personKeys)));
        }
        $items = [];
        foreach ($memberships as $membership) {
            $plan = $plans[$membership->id] ?? null;
            $person = $people->get($membership->person_id);
            $program = $plan instanceof Plan && $plan->first_term_program_id !== null ? $programs->get($plan->first_term_program_id) : null;
            if (! $plan instanceof Plan || ! $person instanceof Person || ! $program instanceof Program || isset($items[$person->id])
                || ! in_array($statuses[$membership->id] ?? null, [MembershipStatus::Good, MembershipStatus::Grace], true)
                || ($completed[$program->id][$person->id] ?? false)) {
                continue;
            }
            $correction = $byMembership[$membership->id];
            $items[$person->id] = new TaskDetails(
                TaskRecordType::Person,
                $person->publicId(),
                $person,
                $correction->created_at->toDateTimeImmutable(),
                firstTerm: new FirstTermDetails($membership->publicId(), Reference::of($plan), Reference::of($program), $this->terms->startedOn($plan, $correction->paid_through, self::coverStart($periods->get($correction->membership_period_id), $correction->paid_through))),
            );
        }

        return array_values($items);
    }

    /**
     * The first day of cover of a span, or a day to fall back on where the span is not read.
     *
     * @param  ?MembershipPeriod  $period  The span.
     * @param  string  $fallback  The day to fall back on, `Y-m-d`.
     */
    private static function coverStart(?MembershipPeriod $period, string $fallback): string
    {
        return $period === null ? $fallback : $period->starts_on;
    }
}
