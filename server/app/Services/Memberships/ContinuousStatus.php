<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStatuses;
use App\Models\Memberships\Membership;
use App\Models\People\HouseholdMember;
use App\Models\People\Suspension;
use App\Support\Memberships\MembershipDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * Continuous good standing, worked out from the periods on record when asked and never stored
 * (docs/design.md MEM-17, VOT-2, MEM-6, P6): who a membership covers on a day, and since when each person
 * has been in good standing without a break up to a day.
 *
 * A day counts as good standing when a paid or assigned period of a membership that covers the person
 * covers that day, as the periods are recorded now, each read by its latest correction, and the person is
 * not suspended at the moment that day is asked about: its last moment, or now for today. So a renewal
 * paid late, inside grace, leaves no gap once its period is recorded from the day after the last one, and
 * a day in grace does not count. A membership covers its holder, and one that covers a household covers
 * each person on the days of their place in it, the holder and the payer included (R207). A membership
 * past its end, or canceled and past its last paid day, covers no day after it.
 *
 * Continuous membership is asked the same way, a day counting where a membership that covers the person
 * stands good or in grace on it by its own standing, and the person is not suspended: so a day in grace
 * keeps the run, as it keeps the person a member, and a lapse breaks it.
 *
 * Each question reads the memberships, their facts, the places in households and the suspensions once
 * for every person asked about, so what it costs does not grow with each person's history.
 */
final readonly class ContinuousStatus
{
    /**
     * @param  MembershipStatuses  $statuses  The facts of the memberships, as standing reads them.
     * @param  MembershipDays  $days  The organization's days, and the moment a day is asked about at.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private MembershipDays $days,
    ) {}

    /**
     * The people a membership covers on a day, each with the membership they are covered through: of
     * those that stand good or in grace on that day as memberships, the best, the newest of equals. A
     * person who is suspended is still covered.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, Membership> By the people's row keys.
     */
    public function coveredOn(string $day): array
    {
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()->orderBy('id')->get()->all());
        $details = $this->statuses->getDetailsByMembership($memberships);
        $households = [];
        $own = [];
        foreach ($memberships as $membership) {
            $status = $details[$membership->id]->getStatusOn($day, false);
            if (! $status->isMember()) {
                continue;
            }
            if ($membership->household_id === null) {
                $own[$membership->person_id][] = [$membership, $status->rank()];
            } else {
                $households[$membership->household_id][] = [$membership, $status->rank()];
            }
        }
        $covering = $own;
        if ($households !== []) {
            $places = HouseholdMember::query()
                ->whereIn('household_id', array_keys($households))
                ->where('first_day', '<=', $day)
                ->where(static fn (Builder $open): Builder => $open->whereNull('last_day')->orWhere('last_day', '>=', $day))
                ->get(['household_id', 'person_id']);
            foreach ($places as $place) {
                foreach ($households[$place->household_id] as $cover) {
                    $covering[$place->person_id][] = $cover;
                }
            }
        }
        $best = [];
        foreach ($covering as $personKey => $covers) {
            $chosen = $covers[0];
            foreach ($covers as [$membership, $rank]) {
                if ($rank > $chosen[1] || ($rank === $chosen[1] && $membership->id > $chosen[0]->id)) {
                    $chosen = [$membership, $rank];
                }
            }
            $best[$personKey] = $chosen[0];
        }

        return $best;
    }

    /**
     * Since when each of some people has been in good standing on every day up to a day, that day
     * included: the first day of the unbroken run of days in good standing that reaches it.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, ?string> By the people's row keys: the first day, `Y-m-d`; null for one not in
     *                             good standing on the day.
     */
    public function goodSince(array $personKeys, string $day): array
    {
        return $this->since($personKeys, $day, self::paidDays(...));
    }

    /**
     * Since when each of some people has been a member on every day up to a day, that day included: in
     * good standing or in grace through a membership that covers them, as each membership's own standing
     * gives it, and not suspended. So a day in grace does not break the run, and a lapse, an end and a
     * suspension do.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, ?string> By the people's row keys: the first day, `Y-m-d`; null for one who is
     *                             not a member on the day.
     */
    public function memberSince(array $personKeys, string $day): array
    {
        return $this->since($personKeys, $day, self::memberDays(...));
    }

    /**
     * Since when each of some people has been covered without a break up to a day, by the days each
     * membership counts, a suspension breaking the run.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  \Closure(MembershipDetails): list<array{0: string, 1: ?string}>  $counted  The days a membership counts.
     * @return array<int, ?string> By the people's row keys; null for one not covered on the day.
     */
    private function since(array $personKeys, string $day, \Closure $counted): array
    {
        if ($personKeys === []) {
            return [];
        }
        $runs = $this->coveredDays($personKeys, $counted);
        $suspended = $this->lastSuspendedDays($personKeys, $day);
        $since = [];
        foreach ($personKeys as $personKey) {
            $run = self::runReaching($runs[$personKey] ?? [], $day);
            $lastSuspended = $suspended[$personKey] ?? null;
            if ($run === null || ($lastSuspended !== null && $lastSuspended >= $day)) {
                $since[$personKey] = null;
            } elseif ($lastSuspended !== null && $lastSuspended >= $run) {
                $since[$personKey] = MembershipDetails::addDays($lastSuspended, 1);
            } else {
                $since[$personKey] = $run;
            }
        }

        return $since;
    }

    /**
     * The days a period covers each person, as runs of days that neither overlap nor touch, the earliest
     * first.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \Closure(MembershipDetails): list<array{0: string, 1: ?string}>  $counted  The days a membership counts.
     * @return array<int, list<array{0: string, 1: ?string}>> By the people's row keys: each run's first
     *                                                        and last day, null for one with no end.
     */
    private function coveredDays(array $personKeys, \Closure $counted): array
    {
        $places = HouseholdMember::query()->whereIn('person_id', $personKeys)->get(['household_id', 'person_id', 'first_day', 'last_day']);
        $householdKeys = array_values(array_unique(array_map(static fn (HouseholdMember $place): int => $place->household_id, array_values($places->all()))));
        /** @var list<Membership> $memberships */
        $memberships = array_values(Membership::query()
            ->where(static function (Builder $query) use ($personKeys, $householdKeys): void {
                $query->where(static fn (Builder $own): Builder => $own->whereIn('person_id', $personKeys)->whereNull('household_id'));
                if ($householdKeys !== []) {
                    $query->orWhereIn('household_id', $householdKeys);
                }
            })
            ->orderBy('id')->get()->all());
        $details = $this->statuses->getDetailsByMembership($memberships);
        $days = [];
        foreach ($memberships as $membership) {
            $spans = $counted($details[$membership->id]);
            if ($membership->household_id === null) {
                foreach ($spans as $span) {
                    $days[$membership->person_id][] = $span;
                }

                continue;
            }
            foreach ($places as $place) {
                if ($place->household_id !== $membership->household_id) {
                    continue;
                }
                foreach ($spans as [$from, $to]) {
                    $first = max($from, $place->first_day);
                    $last = $to === null ? $place->last_day : ($place->last_day === null ? $to : min($to, $place->last_day));
                    if ($last === null || $first <= $last) {
                        $days[$place->person_id][] = [$first, $last];
                    }
                }
            }
        }
        $runs = [];
        foreach ($days as $personKey => $spans) {
            $runs[$personKey] = self::joined($spans);
        }

        return $runs;
    }

    /**
     * The days a membership's periods cover, each period cut at the last day the membership runs.
     *
     * @param  MembershipDetails  $details  The membership's facts.
     * @return list<array{0: string, 1: ?string}> Each period's first and last day, null for one with no end.
     */
    private static function paidDays(MembershipDetails $details): array
    {
        $lastDay = $details->lastDay();
        $days = [];
        foreach ($details->spans as $span) {
            $last = $span->paidThrough === null ? $lastDay : ($lastDay === null ? $span->paidThrough : min($span->paidThrough, $lastDay));
            if ($last === null || $span->startsOn <= $last) {
                $days[] = [$span->startsOn, $last];
            }
        }

        return $days;
    }

    /**
     * The days a membership's own standing is good or grace, as runs, the earliest first: its standing
     * changes only on its boundary days, so each run is read from them.
     *
     * @param  MembershipDetails  $details  The membership's facts.
     * @return list<array{0: string, 1: ?string}> Each run's first and last day, null for one with no end.
     */
    private static function memberDays(MembershipDetails $details): array
    {
        $days = [];
        $boundaries = $details->boundaryDays();
        foreach ($boundaries as $index => $from) {
            if ($details->getStatusOn($from, false)->isMember()) {
                $next = $boundaries[$index + 1] ?? null;
                $days[] = [$from, $next === null ? null : MembershipDetails::addDays($next, -1)];
            }
        }

        return $days;
    }

    /**
     * Runs of days joined where they overlap or touch, the earliest first.
     *
     * @param  list<array{0: string, 1: ?string}>  $spans  First and last days, null for no end.
     * @return list<array{0: string, 1: ?string}>
     */
    private static function joined(array $spans): array
    {
        usort($spans, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        $runs = [];
        foreach ($spans as [$from, $to]) {
            $last = count($runs) - 1;
            if ($last >= 0 && ($runs[$last][1] === null || $from <= MembershipDetails::addDays($runs[$last][1], 1))) {
                if ($runs[$last][1] !== null && ($to === null || $to > $runs[$last][1])) {
                    $runs[$last][1] = $to;
                }

                continue;
            }
            $runs[] = [$from, $to];
        }

        return $runs;
    }

    /**
     * The first day of the run that holds a day; null where none does.
     *
     * @param  list<array{0: string, 1: ?string}>  $runs  The runs, neither overlapping nor touching.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function runReaching(array $runs, string $day): ?string
    {
        foreach ($runs as [$from, $to]) {
            if ($from <= $day && ($to === null || $day <= $to)) {
                return $from;
            }
        }

        return null;
    }

    /**
     * The last day up to a day on which each of some people was suspended at the moment that day is asked
     * about, by the people part's one rule: a suspension holds from its start, and its end no longer holds.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, string> By the people's row keys, `Y-m-d`; a person never suspended by then is left out.
     */
    private function lastSuspendedDays(array $personKeys, string $day): array
    {
        $last = [];
        foreach (Suspension::query()->whereIn('person_id', $personKeys)->where('starts_at', '<=', $this->days->momentOf($day)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'))->get(['person_id', 'starts_at', 'ends_at']) as $suspension) {
            $first = $this->days->dayOf($suspension->starts_at);
            if ($this->days->momentOf($first) < $suspension->starts_at) {
                $first = MembershipDetails::addDays($first, 1);
            }
            $until = $day;
            if ($suspension->ends_at !== null) {
                $ended = $this->days->dayOf($suspension->ends_at);
                $until = min($day, $this->days->momentOf($ended) < $suspension->ends_at ? $ended : MembershipDetails::addDays($ended, -1));
            }
            if ($first <= $until && (! isset($last[$suspension->person_id]) || $until > $last[$suspension->person_id])) {
                $last[$suspension->person_id] = $until;
            }
        }

        return $last;
    }
}
