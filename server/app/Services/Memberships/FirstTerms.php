<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\RefundedMembershipTerms;
use App\Contracts\SettingsReader;
use App\Enums\Memberships\PeriodSource;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\Programs\Program;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\WaitingFirstTerm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The first terms that wait for a program, read (docs/design.md MEM-24): the one place that says whether a
 * membership's first term has not started yet, and the first term a plan bills. A plan may name a program its
 * first term starts after. A new member's first term on it is paid with no last day, and its payment records
 * the span from the first day of cover with no end; until a correction gives that span its last day, which
 * is the start, the term waits. So a waiting first term is a span recorded by `payment` with no last day and
 * no correction, and nothing else is stored for it (P6). It decides nothing and writes nothing: the start is
 * {@see FirstTermStarts}'s. A membership that has ended waits for nothing, nor does a first term refunded or
 * voided whole: its span is taken off as any term given back is ({@see RefundedMembershipTerms}).
 */
final readonly class FirstTerms
{
    /**
     * @param  SettingsReader  $settings  The limit on the first term's start.
     * @param  MembershipPlans  $plans  The plan each membership is on, whose program its first term waits for.
     * @param  RefundedMembershipTerms  $givenBack  The first terms refunded or voided whole, which wait for nothing.
     */
    public function __construct(
        private SettingsReader $settings,
        private MembershipPlans $plans,
        private RefundedMembershipTerms $givenBack,
    ) {}

    /**
     * The program a plan's first term starts after, retired or not; null where it names none.
     *
     * @param  Plan  $plan  The plan.
     */
    public function programOf(Plan $plan): ?Program
    {
        return $plan->first_term_program_id === null ? null : Program::query()->whereKey($plan->first_term_program_id)->first();
    }

    /**
     * The programs some plans' first terms start after, by the plan's row key, in one statement; a plan that
     * names none is left out.
     *
     * @param  list<Plan>  $plans  The plans.
     * @return array<int, Program>
     */
    public function programsOf(array $plans): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (Plan $plan): ?int => $plan->first_term_program_id, $plans), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $programs = Program::query()->whereIn('id', $keys)->get()->keyBy('id');
        $answers = [];
        foreach ($plans as $plan) {
            $program = $plan->first_term_program_id === null ? null : $programs->get($plan->first_term_program_id);
            if ($program instanceof Program) {
                $answers[$plan->id] = $program;
            }
        }

        return $answers;
    }

    /**
     * The days the first term of a plan bills from a first day: a whole term from that day, or, where the
     * term waits for the plan's program, that day with no last day.
     *
     * @param  Plan  $plan  The plan.
     * @param  string  $firstDay  The first day of cover, `Y-m-d`.
     * @param  bool  $waits  Whether the term waits for the program: the plan names one and the holder has not completed it.
     */
    public function firstTerm(Plan $plan, string $firstDay, bool $waits): LineTerm
    {
        return new LineTerm($firstDay, $waits ? null : (new Term(new BillingDay($firstDay), $plan->term, $firstDay))->lastDay);
    }

    /**
     * What the line of a plan's first term says: its days, or, for a term that waits, the program it starts after.
     *
     * @param  Plan  $plan  The plan.
     * @param  LineTerm  $term  The term's days.
     */
    public function words(Plan $plan, LineTerm $term): string
    {
        if ($term->endsOn !== null) {
            return "{$plan->name} membership, {$term->startsOn} to {$term->endsOn}";
        }
        $program = $this->programOf($plan);

        return "{$plan->name} membership, first {$plan->term->word()} from completing ".($program === null ? 'the program' : $program->name);
    }

    /**
     * The first term of a membership whose days wait, a term from a day: its last day.
     *
     * @param  Plan  $plan  The membership's plan.
     * @param  string  $startsOn  The day the term starts, `Y-m-d`.
     */
    public function lastDayFrom(Plan $plan, string $startsOn): string
    {
        return (new Term(new BillingDay($startsOn), $plan->term, $startsOn))->lastDay;
    }

    /**
     * The day a first term that waited started, worked back from the day its correction ends it: the day a term
     * of the plan from which ends there. Where two days give the same end, as the 28th and the 31st of a month
     * before a short month do, the first day of cover plus the limit is chosen where it is one of them, and the
     * latest otherwise.
     *
     * @param  Plan  $plan  The membership's plan.
     * @param  string  $paidThrough  The day the correction ends the span, `Y-m-d`.
     * @param  string  $coverStartsOn  The first day of cover, `Y-m-d`.
     */
    public function startedOn(Plan $plan, string $paidThrough, string $coverStartsOn): string
    {
        $back = (new \DateTimeImmutable($paidThrough.' 00:00:00', new \DateTimeZone('UTC')))->modify('+1 day')->modify($plan->term->word() === 'year' ? '-1 year' : '-1 month')->format('Y-m-d');
        $found = [];
        for ($offset = -4; $offset <= 4; $offset++) {
            $day = MembershipDetails::addDays($back, $offset);
            if ($day >= $coverStartsOn && $this->lastDayFrom($plan, $day) === $paidThrough) {
                $found[] = $day;
            }
        }
        $limit = $this->limitDays();
        $limitDay = $limit === null ? null : MembershipDetails::addDays($coverStartsOn, $limit);

        return $limitDay !== null && in_array($limitDay, $found, true) ? $limitDay : ($found === [] ? $coverStartsOn : $found[count($found) - 1]);
    }

    /**
     * The limit on the first term's start, in days from the first day of cover; null where the setting is 0,
     * no limit, so a first term waits for the program alone.
     */
    public function limitDays(): ?int
    {
        $days = $this->settings->integer(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS);

        return $days > 0 ? $days : null;
    }

    /**
     * The first terms of some memberships that wait, by the membership's row key, in two statements however
     * many; a membership whose first term does not wait is left out.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, WaitingFirstTerm>
     */
    public function waitingOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $periods = self::open()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))->orderBy('id')->get()->all();

        return $this->of(array_values($periods), $memberships);
    }

    /**
     * Every membership whose first term waits, the oldest first, for the daily job; in three statements.
     *
     * @return list<array{0: Membership, 1: WaitingFirstTerm}>
     */
    public function allWaiting(): array
    {
        $periods = array_values(self::open()->orderBy('id')->get()->all());
        if ($periods === []) {
            return [];
        }
        $memberships = array_values(Membership::query()->whereIn('id', array_map(static fn (MembershipPeriod $period): int => $period->membership_id, $periods))->orderBy('id')->get()->all());
        $waiting = $this->of($periods, $memberships);
        $answers = [];
        foreach ($memberships as $membership) {
            if (isset($waiting[$membership->id])) {
                $answers[] = [$membership, $waiting[$membership->id]];
            }
        }

        return $answers;
    }

    /**
     * The waiting terms of the memberships some open spans belong to.
     *
     * @param  list<MembershipPeriod>  $periods  The open spans, the oldest first.
     * @param  list<Membership>  $memberships  The memberships they may belong to.
     * @return array<int, WaitingFirstTerm>
     */
    private function of(array $periods, array $memberships): array
    {
        if ($periods === []) {
            return [];
        }
        $today = $this->plans->today();
        // A membership that has ended, and a first term given back whole, wait for nothing (MEM-24).
        $live = array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->ends_on === null || $membership->ends_on >= $today));
        $plans = $this->plans->plansOn($live, $today);
        $givenBack = [];
        foreach ($this->givenBack->getByMembership($live) as $membershipKey => $terms) {
            foreach ($terms as $term) {
                if ($term['paidThrough'] === null) {
                    $givenBack[$membershipKey.'/'.$term['startsOn']] = true;
                }
            }
        }
        $limit = $this->limitDays();
        $waiting = [];
        foreach ($periods as $period) {
            if (isset($waiting[$period->membership_id]) || ! isset($plans[$period->membership_id]) || isset($givenBack[$period->membership_id.'/'.$period->starts_on])) {
                continue;
            }
            $waiting[$period->membership_id] = new WaitingFirstTerm($period->membership_id, $period, $plans[$period->membership_id]->first_term_program_id, $limit === null ? null : MembershipDetails::addDays($period->starts_on, $limit));
        }

        return $waiting;
    }

    /**
     * The spans a payment recorded with no last day and no correction: the first terms that wait. A
     * membership without charge records its open span by `assignment`, so it is never one.
     *
     * @return Builder<MembershipPeriod>
     */
    private static function open(): Builder
    {
        return MembershipPeriod::query()
            ->whereNull('paid_through')
            ->where('recorded_by', PeriodSource::Payment)
            ->whereNotExists(static function (QueryBuilder $corrections): void {
                $corrections->selectRaw('1')->from('membership_period_corrections')->whereColumn('membership_period_corrections.membership_period_id', 'membership_periods.id');
            });
    }
}
