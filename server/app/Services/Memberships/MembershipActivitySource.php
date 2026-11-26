<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Households;
use App\Contracts\People\Suspensions;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipActivity;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Memberships\MembershipFacts;
use Illuminate\Database\Eloquent\Builder;

/**
 * The membership lines of a person's activity (docs/design.md ADM-2, R525, MEM-2, MEM-6, MEM-7, MEM-10,
 * MEM-17, P6): each membership that covers them starting, changing plan, being canceled, ending and
 * lapsing, and each suspension of the person and its end. Its memberships are those the list of the
 * person's memberships gives: held by them, or covering a household they are in.
 *
 * Nothing is stored. A start, an end and a lapse are worked out from the facts standing reads, through
 * {@see MembershipFacts}, the one function that decides: a membership started on its first span's day, or
 * on the day the person's place in its household began where that is later; it ended the day after its
 * last day; and it lapsed on each day the function answers lapsed where the day before it answered good or
 * in grace. A day is a line at the moment the day begins in the organization's time zone, and a line is
 * given once its moment has come. A plan change is read once it took effect, a cancellation while it
 * stands, a suspension from its start and its end once that has come.
 *
 * Lines at one moment come by their record's public id, the greater first, compared byte by byte. The page
 * is read in a fixed number of statements however many memberships, spans and suspensions the person has.
 * No reason an admin wrote is a fact of a line.
 */
final readonly class MembershipActivitySource implements ActivitySource
{
    /** How a moment is written for the database: with its microseconds and its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The standings from which falling to lapsed is a lapse. */
    private const array IN_FORCE = [Standing::Good, Standing::Grace];

    /**
     * @param  MembershipDays  $days  The organization's days and the time now.
     * @param  Households  $households  The households a person is in, and when their place began.
     * @param  MembershipStandings  $standings  The facts of each membership, as standing reads them.
     * @param  MembershipPlans  $plans  The plans each membership has been on.
     * @param  PeriodCorrections  $corrections  The day each span now ends.
     * @param  Suspensions  $suspensions  The person's suspensions.
     */
    public function __construct(
        private MembershipDays $days,
        private Households $households,
        private MembershipStandings $standings,
        private MembershipPlans $plans,
        private PeriodCorrections $corrections,
        private Suspensions $suspensions,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Membership;
    }

    /**
     * The permission that shows its lines: seeing the person's memberships.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersMembershipView, Permission::MembersMembershipMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return false;
    }

    /**
     * The lines it derives of the memberships that cover the person, and their suspensions begun and ended, each counted in one statement.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        $now = $this->days->now();
        $at = self::moment($now);

        return count($this->membershipLines($person, $now))
            + CursorPager::cappedCount($this->suspensions->ofPerson($person)->where('starts_at', '<=', $at))
            + CursorPager::cappedCount($this->suspensions->ofPerson($person)->whereNotNull('ends_at')->where('ends_at', '<=', $at));
    }

    /**
     * The person's membership and suspension lines that the bound lets through, newest first, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        $now = $this->days->now();
        $lines = [...$this->membershipLines($person, $now), ...$this->suspensionLines($person, $bound, $limit, $now)];
        $lines = array_values(array_filter($lines, static fn (ActivityLine $line): bool => self::admits($bound, $line)));
        usort($lines, static fn (ActivityLine $one, ActivityLine $other): int => ($other->at <=> $one->at) ?: strcmp($other->recordId->value, $one->recordId->value));

        return array_slice($lines, 0, $limit);
    }

    /**
     * Every line of the memberships that cover the person whose moment has come: read and worked out from
     * their facts, all of them read together.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @return list<ActivityLine>
     */
    private function membershipLines(Person $person, \DateTimeImmutable $now): array
    {
        $today = $this->days->dayOf($now);
        $households = $this->households->householdKeysOn([$person->id], $today)[$person->id] ?? [];
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->where(static function (Builder $query) use ($person, $households): void {
            $query->where(static fn (Builder $own): Builder => $own->where('person_id', $person->id)->whereNull('household_id'));
            if ($households !== []) {
                $query->orWhereIn('household_id', $households);
            }
        })->orderBy('id')->get()->all());
        if ($memberships === []) {
            return [];
        }
        $ids = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $byKey = array_combine($ids, $memberships);
        $facts = $this->standings->factsOf($memberships);
        $timelines = $this->plans->timelines($memberships);
        $changes = MembershipPlanChange::query()->whereIn('membership_id', $ids)
            ->whereIn('state', [PlanChangeState::Applied->value, PlanChangeState::Scheduled->value])
            ->where('effective_on', '<=', $today)->orderBy('id')->get();
        $planKeys = [];
        foreach ($timelines as $timeline) {
            foreach ($timeline as $entry) {
                $planKeys[$entry['planKey']] = $entry['planKey'];
            }
        }
        foreach ($changes as $change) {
            $planKeys[$change->from_plan_id] = $change->from_plan_id;
            $planKeys[$change->to_plan_id] = $change->to_plan_id;
        }
        /** @var array<int, Plan> $plans */
        $plans = Plan::query()->whereKey(array_values($planKeys))->get()->keyBy('id')->all();
        $periods = MembershipPeriod::query()->whereIn('membership_id', $ids)->orderBy('id')->get();
        /** @var list<int> $periodIds */
        $periodIds = $periods->modelKeys();
        $corrected = $this->corrections->latest($periodIds);
        $spansOf = [];
        foreach ($periods as $period) {
            $spansOf[$period->membership_id][] = ['period' => $period, 'paidThrough' => array_key_exists($period->id, $corrected) ? $corrected[$period->id] : $period->paid_through];
        }
        $placesBegan = $this->households->placesBeganBy([$person->id], $today)[$person->id] ?? [];

        $lines = [];
        foreach ($memberships as $membership) {
            $theirs = $facts[$membership->id];
            $timeline = $timelines[$membership->id];
            $factsOn = static fn (string $day): array => self::planFacts($membership, $plans[MembershipPlans::keyOn($timeline, $day)] ?? null);
            $startedOn = $theirs->startedOn();
            if ($startedOn !== null) {
                $placeBegan = $membership->household_id === null ? null : ($placesBegan[$membership->household_id] ?? null);
                $coveredFrom = $placeBegan !== null && $placeBegan > $startedOn ? $placeBegan : $startedOn;
                $lines[] = new ActivityLine(MembershipActivity::Started, $this->days->startOf($coveredFrom), $membership->publicId(), $factsOn($coveredFrom));
            }
            if ($membership->canceled_at !== null) {
                $lines[] = new ActivityLine(MembershipActivity::Canceled, $membership->canceled_at->toDateTimeImmutable(), $membership->publicId(), $factsOn($this->days->dayOf($membership->canceled_at)));
            }
            $lastDay = $theirs->lastDay();
            if ($lastDay !== null) {
                $lines[] = new ActivityLine(MembershipActivity::Ended, $this->days->startOf(MembershipFacts::addDays($lastDay, 1)), $membership->publicId(), $factsOn($lastDay));
            }
            foreach (self::lapsedOn($theirs, $today) as $day) {
                $span = self::spanRunOut($spansOf[$membership->id] ?? [], $theirs->lastPaidBy($day), $day);
                if ($span !== null) {
                    $lines[] = new ActivityLine(MembershipActivity::Lapsed, $this->days->startOf($day), $span->publicId(), $factsOn($day));
                }
            }
        }
        foreach ($changes as $change) {
            $membership = $byKey[$change->membership_id];
            $from = $plans[$change->from_plan_id] ?? null;
            $to = $plans[$change->to_plan_id] ?? null;
            $lines[] = new ActivityLine(MembershipActivity::PlanChanged, $this->days->startOf($change->effective_on), $change->publicId(), [
                ...self::planFacts($membership, $to),
                'fromPlan' => $from === null ? '' : $from->name,
                'toPlan' => $to === null ? '' : $to->name,
            ]);
        }

        return array_values(array_filter($lines, static fn (ActivityLine $line): bool => $line->at <= $now));
    }

    /**
     * The person's suspensions and their ends that the bound lets through and whose moment has come,
     * newest first, at most the limit of each.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @return list<ActivityLine>
     */
    private function suspensionLines(Person $person, ActivityBound $bound, int $limit, \DateTimeImmutable $now): array
    {
        $at = self::moment($now);
        $begun = $this->suspensions->ofPerson($person)->where('starts_at', '<=', $at);
        self::bounded($begun, $bound, 'starts_at');
        $ended = $this->suspensions->ofPerson($person)->whereNotNull('ends_at')->where('ends_at', '<=', $at);
        self::bounded($ended, $bound, 'ends_at');
        $lines = [];
        foreach ($begun->orderByDesc('starts_at')->orderByRaw('public_id COLLATE "C" DESC')->limit($limit)->get() as $suspension) {
            $lines[] = new ActivityLine(MembershipActivity::Suspended, $suspension->starts_at->toDateTimeImmutable(), $suspension->publicId());
        }
        foreach ($ended->orderByDesc('ends_at')->orderByRaw('public_id COLLATE "C" DESC')->limit($limit)->get() as $suspension) {
            $lines[] = new ActivityLine(MembershipActivity::Reinstated, ($suspension->ends_at ?? throw new \LogicException('A suspension that ended has its end.'))->toDateTimeImmutable(), $suspension->publicId());
        }

        return $lines;
    }

    /**
     * The days by today on which a membership lapsed: each day its own standing is lapsed where the day
     * before it was good or in grace, found by asking the facts on the days its standing can change.
     *
     * @param  MembershipFacts  $facts  The membership's facts.
     * @param  string  $today  Today, `Y-m-d`.
     * @return list<string>
     */
    private static function lapsedOn(MembershipFacts $facts, string $today): array
    {
        $days = $facts->boundaryDays();
        if ($days === []) {
            return [];
        }
        $before = $facts->standingOn(MembershipFacts::addDays($days[0], -1), false);
        $lapsed = [];
        foreach ($days as $day) {
            if ($day > $today) {
                break;
            }
            $standing = $facts->standingOn($day, false);
            if ($standing === Standing::Lapsed && in_array($before, self::IN_FORCE, true)) {
                $lapsed[] = $day;
            }
            $before = $standing;
        }

        return $lapsed;
    }

    /**
     * The span whose paid-through day ran out when a membership lapsed: of those begun by the day, the
     * latest whose last paid day, by its latest correction, is the last paid day the facts give.
     *
     * @param  list<array{period: MembershipPeriod, paidThrough: ?string}>  $spans  The membership's spans, in row order.
     * @param  ?string  $lastPaid  The last paid day of the spans begun by the day.
     * @param  string  $day  The day it lapsed, `Y-m-d`.
     */
    private static function spanRunOut(array $spans, ?string $lastPaid, string $day): ?MembershipPeriod
    {
        $found = null;
        foreach ($spans as $span) {
            if ($span['period']->starts_on <= $day && $span['paidThrough'] === $lastPaid) {
                $found = $span['period'];
            }
        }

        return $found;
    }

    /**
     * The facts every membership line carries: the membership, and the plan it was on.
     *
     * @param  Membership  $membership  The membership.
     * @param  ?Plan  $plan  The plan it was on at the line's moment.
     * @return array<string, string>
     */
    private static function planFacts(Membership $membership, ?Plan $plan): array
    {
        return ['membershipId' => $membership->public_id, 'planId' => $plan === null ? '' : $plan->public_id, 'plan' => $plan === null ? '' : $plan->name];
    }

    /**
     * Whether a bound lets a line through: by its moment, and at the moment of the line the bound is
     * after, by its record's public id coming after that line's, byte by byte.
     *
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  ActivityLine  $line  The line.
     */
    private static function admits(ActivityBound $bound, ActivityLine $line): bool
    {
        if ($bound->moment === null || $bound->afterRecordId === null) {
            return $bound->admitsMoment($line->at);
        }

        return $line->at < $bound->moment || ($line->at == $bound->moment && strcmp($line->recordId->value, $bound->afterRecordId->value) < 0);
    }

    /**
     * Keep a query of suspensions to the lines a bound lets through.
     *
     * @param  Builder<Suspension>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  'starts_at'|'ends_at'  $column  The column of a line's moment.
     */
    private static function bounded(Builder $query, ActivityBound $bound, string $column): void
    {
        if ($bound->moment === null) {
            return;
        }
        $moment = self::moment($bound->moment);
        if ($bound->afterRecordId === null) {
            $query->where($column, $bound->momentIncluded ? '<=' : '<', $moment);

            return;
        }
        $after = $bound->afterRecordId->value;
        $query->where(static fn (Builder $older): Builder => $older->where($column, '<', $moment)->orWhere(static fn (Builder $same): Builder => $same->where($column, '=', $moment)->whereRaw('public_id COLLATE "C" < ?', [$after])));
    }

    /**
     * A moment as the database is given it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private static function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
    }
}
