<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\GraceExtensions;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Memberships\RefundedMembershipTerms;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PeriodSource;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\Memberships\PlanGracePeriod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Api\RequestMemo;
use App\Support\Memberships\CoverStart;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use App\Support\Memberships\PersonStatus;
use App\Support\Memberships\StatusConditions;
use Illuminate\Database\Eloquent\Builder;

/**
 * MembershipStatus, derived when it is asked and never stored (docs/design.md MEM-6, MEM-17, P6): it reads a
 * membership's facts, hands them to {@see MembershipDetails}, the one function that decides, and asks the
 * people part whether the holder was suspended at the moment asked about (MEM-10).
 *
 * The facts of many memberships are read together, a few queries for a whole page, so a list derives
 * every row's standing at once. Everything is read as it held on the day asked about, past or now: the
 * plan's grace that applied on that day, from its grace periods with the day each began; the people of
 * a household a family membership covers, from each place's first and last day; and whether the person
 * was suspended, which the people part's {@see SuspensionRepository} answers by its one rule. A membership read by
 * itself is suspended by the person it belongs to now, its holder or its household's payer. A membership that
 * covers a household counts for a person through their place in the household alone (R207). A span is
 * read by its latest correction ({@see PeriodCorrections}), and by its own day while the corrections'
 * migration is pending.
 *
 * A standing condition ({@see StatusConditions}) can hold a person at pending: every answer about a
 * person, and a membership's answer for the person it is answered as, asks the conditions once, about each
 * person with the day each membership began to cover them, and a membership the conditions hold for a
 * person is pending for them where it would stand good or in grace (the plan's decision 44). A membership
 * that covers a household began to cover a person on the later of its first span's day and the day they
 * first had a place in the household. A membership the import source bills is asked about by no
 * condition, since that system is in charge of its standing (MIG-25). A membership's own standing
 * ({@see getOwnStatusesAt()}), and its facts, never ask.
 */
final readonly class MembershipStatusService implements MembershipStatuses
{
    /**
     * The own standings of a membership that make the person it covers a member already.
     *
     * @var list<MembershipStatus>
     */
    private const array IN_FORCE = [MembershipStatus::Pending, MembershipStatus::Good, MembershipStatus::Grace];

    /**
     * @param  MembershipDays  $days  The organization's days and the time now.
     * @param  HouseholdRepository  $households  The households a person was in on a day.
     * @param  SuspensionRepository  $suspensions  Who was suspended at a moment.
     * @param  PeriodCorrections  $corrections  The day each span now ends.
     * @param  StatusConditions  $conditions  What can hold a person at pending.
     * @param  RefundedMembershipTerms  $givenBack  The terms whose dues were given back, so that they are not paid.
     * @param  MembershipPlans  $plans  The plan each membership is on, on each day.
     * @param  GraceExtensions  $extensions  The admins' extensions of each membership's grace.
     * @param  FirstTerms  $firstTerms  The day a first term that waited for a program started, worked back from its span.
     * @param  RequestMemo  $memo  Keeps each membership's facts, and the memberships that cover a person on a day, for a request that only reads, so the permission function and the answer read them once.
     */
    public function __construct(
        private MembershipDays $days,
        private HouseholdRepository $households,
        private SuspensionRepository $suspensions,
        private PeriodCorrections $corrections,
        private StatusConditions $conditions,
        private RefundedMembershipTerms $givenBack,
        private MembershipPlans $plans,
        private GraceExtensions $extensions,
        private RequestMemo $memo,
        private FirstTerms $firstTerms,
    ) {}

    /**
     * Where a membership stands at a moment.
     *
     * @param  Membership  $membership  The membership.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function getMembershipStatusAt(Membership $membership, \DateTimeImmutable $at): MembershipStatus
    {
        return $this->getMembershipStatusesAt([$membership], $at)[$membership->id];
    }

    /**
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function getStatusAt(Person $person, \DateTimeImmutable $at): PersonStatus
    {
        $day = $this->days->dayOf($at);
        $memberships = $this->covering($person, $day);
        $details = $this->getDetailsAt($memberships, $at);

        [$personal, $waiting] = $this->getPersonalStatusesAt([$person->id => $memberships], $at, $details);

        return self::getStatusFrom($memberships, $personal[$person->id], $this->suspendedAt([$person->id], $at)[$person->id], $details, $waiting[$person->id]);
    }

    /**
     * Where a person stands on a day.
     *
     * @param  Person  $person  The person.
     * @param  string  $date  The day, `Y-m-d`.
     */
    #[\Override]
    public function getStatusOnDate(Person $person, string $date): PersonStatus
    {
        return $this->getStatusAt($person, $this->days->momentOf($date));
    }

    /**
     * Whether a person was a member on a day through a membership other than one: the question a hook
     * about that one answers for its listeners (INT-7), so none derives standing again to tell.
     *
     * @param  Person  $person  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @param  Membership  $other  The membership left out.
     */
    public function memberOnThroughAnother(Person $person, string $day, Membership $other): bool
    {
        $memberships = array_values(array_filter($this->covering($person, $day), static fn (Membership $membership): bool => $membership->id !== $other->id));
        $at = $this->days->momentOf($day);
        if ($memberships === [] || $this->suspendedAt([$person->id], $at)[$person->id]) {
            return false;
        }
        // A membership a standing condition holds the person at pending for makes them no member through it.
        foreach ($this->getPersonalStatusesAt([$person->id => $memberships], $at, $this->getDetailsAt($memberships, $at))[0][$person->id] as $status) {
            if ($status->isMember()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a person stands now.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getStatusNow(Person $person): PersonStatus
    {
        return $this->getStatusAt($person, $this->days->now());
    }

    /**
     * Where each of some people stands now.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?MembershipStatus> By the people's row keys; null for one no membership covers and
     *                                       who is not suspended.
     */
    #[\Override]
    public function getStatusesNow(array $people): array
    {
        return $this->getStatusesAt($people, $this->days->now());
    }

    /**
     * Where each of some people stood at a moment.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, ?MembershipStatus> By the people's row keys; null for one no membership covered and who
     *                                       was not suspended then.
     */
    #[\Override]
    public function getStatusesAt(array $people, \DateTimeImmutable $at): array
    {
        return array_map(static fn (PersonStatus $status): ?MembershipStatus => $status->status, $this->getPersonStatusesAt($people, $at));
    }

    /**
     * Where each of some people stands now, with the membership it comes from and that membership's
     * paid-through day, in the same few reads as {@see getStatusesNow()}.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, PersonStatus> By the people's row keys.
     */
    #[\Override]
    public function getPersonStatusesNow(array $people): array
    {
        return $this->getPersonStatusesAt($people, $this->days->now());
    }

    /**
     * Where each of some people stood at a moment, whole: the standing, the membership it came from and
     * its paid-through day, as {@see getPeopleStatusesAtMoments()} answers for one moment.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, PersonStatus> By the people's row keys.
     */
    #[\Override]
    public function getPersonStatusesAt(array $people, \DateTimeImmutable $at): array
    {
        return $this->getPeopleStatusesAtMoments([['people' => $people, 'at' => $at]])[0];
    }

    /**
     * Where each of some people stood at each of some moments, as {@see getStatusesAt()} answers for one moment.
     *
     * @param  list<array{people: list<Person>, at: \DateTimeImmutable}>  $asked  The people asked about at each moment.
     * @return list<array<int, ?MembershipStatus>> In the order asked, by the people's row keys.
     */
    #[\Override]
    public function getStatusesAtMoments(array $asked): array
    {
        return array_map(static fn (array $statuses): array => array_map(static fn (PersonStatus $status): ?MembershipStatus => $status->status, $statuses), $this->getPeopleStatusesAtMoments($asked));
    }

    /**
     * Where each of some people stood at each of some moments, whole: the standing, the membership it came
     * from and its paid-through day. The memberships that cover them, those memberships' facts, the days
     * they first had their places, the standing conditions and the suspensions are each read once for
     * every moment asked, so the reads do not grow with the moments or the people.
     *
     * @param  list<array{people: list<Person>, at: \DateTimeImmutable}>  $asked  The people asked about at each moment.
     * @return list<array<int, PersonStatus>> In the order asked, by the people's row keys.
     */
    public function getPeopleStatusesAtMoments(array $asked): array
    {
        $groups = array_map(fn (array $one): array => [
            'personKeys' => array_values(array_unique(array_map(static fn (Person $person): int => $person->id, $one['people']))),
            'day' => $this->days->dayOf($one['at']),
            'at' => $one['at'],
        ], $asked);
        $covering = $this->coveringOnDays($groups);
        $memberships = [];
        foreach ($covering as $theirs) {
            foreach ($theirs as $covers) {
                foreach ($covers as $membership) {
                    $memberships[$membership->id] = $membership;
                }
            }
        }
        $details = $this->getDetailsByMembership(array_values($memberships));
        $placesBegan = $this->households->getMemberSinceDatesOnDates($groups);
        $detailsAt = [];
        $covers = [];
        foreach ($groups as $position => $group) {
            $detailsAt[$position] = [];
            foreach ($covering[$position] as $theirs) {
                foreach ($theirs as $membership) {
                    $detailsAt[$position][$membership->id] ??= $details[$membership->id]->asOf($group['at']);
                }
            }
            $covers[$position] = self::coversOf($covering[$position], $detailsAt[$position], $placesBegan[$position]);
        }
        $held = $this->conditions->heldAt(array_map(static fn (array $group, array $theirs): array => ['covers' => array_values($theirs), 'at' => $group['at']], $groups, $covers));
        $suspended = $this->suspensions->listSuspendedAtMoments($groups);
        $statuses = [];
        foreach ($groups as $position => $group) {
            $personal = self::getPersonalStatusesOn($covering[$position], $group['day'], $detailsAt[$position], $placesBegan[$position], $held[$position]);
            $waiting = self::waitingOn($covering[$position], $group['day'], $detailsAt[$position], $placesBegan[$position], $held[$position]);
            $suspendedThen = array_flip($suspended[$position]);
            $statuses[$position] = [];
            foreach ($group['personKeys'] as $personKey) {
                $statuses[$position][$personKey] = self::getStatusFrom($covering[$position][$personKey], $personal[$personKey], isset($suspendedThen[$personKey]), $detailsAt[$position], $waiting[$personKey]);
            }
        }

        return array_values($statuses);
    }

    /**
     * The plan a household's account is on now.
     *
     * @param  Household  $household  The household.
     */
    #[\Override]
    public function getHouseholdPlanNow(Household $household): ?Plan
    {
        $memberships = array_values(Membership::query()->where('household_id', $household->id)->orderBy('id')->get()->all());
        $best = null;
        $bestStatus = null;
        foreach ($this->getOwnStatusesAt($memberships, $this->days->now()) as $id => $status) {
            if ($status !== MembershipStatus::Ended && ($bestStatus === null || $status->rank() >= $bestStatus->rank())) {
                [$best, $bestStatus] = [$id, $status];
            }
        }
        if ($best === null) {
            return null;
        }
        foreach ($memberships as $membership) {
            if ($membership->id === $best) {
                return $this->plans->now($membership);
            }
        }

        return null;
    }

    /**
     * The standing of each of some memberships at one moment, by their row keys: suspended where the
     * person it is answered as was suspended then, who is the one {@see Membership::personKey()} names,
     * its holder or the payer now of the household it covers (R207, MEM-10), and never its first holder
     * once they are not that person.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, MembershipStatus>
     */
    public function getMembershipStatusesAt(array $memberships, \DateTimeImmutable $at): array
    {
        $details = $this->getDetailsAt($memberships, $at);
        $answeredAs = $this->answeredAs($memberships);
        $suspended = $this->suspendedAt(array_values($answeredAs), $at);
        $day = $this->days->dayOf($at);
        $placesBegan = $this->households->getMemberSinceDates(array_values(array_unique($answeredAs)), $day);
        $covers = [];
        foreach ($memberships as $membership) {
            $covers[$membership->id] = self::coverOf($answeredAs[$membership->id], $membership, $details[$membership->id], $placesBegan);
        }
        $held = $this->conditions->held(array_values(array_filter($covers)), $at);
        $statuses = [];
        foreach ($memberships as $membership) {
            $cover = $covers[$membership->id];
            $statuses[$membership->id] = $details[$membership->id]->getStatusOn($day, $suspended[$answeredAs[$membership->id]], $cover !== null && isset($held[$cover->key()]));
        }

        return $statuses;
    }

    /**
     * The person each of some memberships is answered as, by the memberships' row keys: what
     * {@see Membership::personKey()} decides, with the households they cover read together and handed to
     * each membership, so a page reads them once.
     *
     * @param  list<Membership>  $memberships  The memberships; each is given its household.
     * @return array<int, int> The people's row keys.
     */
    public function answeredAs(array $memberships): array
    {
        $householdIds = array_values(array_unique(array_filter(array_map(static fn (Membership $membership): ?int => $membership->household_id, $memberships))));
        $households = $householdIds === [] ? [] : Household::query()->whereKey($householdIds)->get()->keyBy('id')->all();
        $people = [];
        foreach ($memberships as $membership) {
            if ($membership->household_id !== null && ! $membership->relationLoaded('household')) {
                $membership->setRelation('household', $households[$membership->household_id] ?? null);
            }
            $people[$membership->id] = $membership->personKey();
        }

        return $people;
    }

    /**
     * The standing of each of some memberships at one moment as memberships, leaving their holders'
     * suspensions out, by their row keys: the one answer to whether a membership still covers what it
     * covers (MEM-2, D187). A suspended holder's membership that has ended has ended, and one that has
     * not still covers its household, so a suspension never changes which plan a household is on.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, MembershipStatus>
     */
    #[\Override]
    public function getOwnStatusesAt(array $memberships, \DateTimeImmutable $at): array
    {
        $details = $this->getDetailsAt($memberships, $at);
        $day = $this->days->dayOf($at);
        $statuses = [];
        foreach ($memberships as $membership) {
            $statuses[$membership->id] = $details[$membership->id]->getStatusOn($day, false);
        }

        return $statuses;
    }

    /**
     * Whether a membership that covers a person at a moment is pending, good or in grace as a membership.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function isCoveredAt(Person $person, \DateTimeImmutable $at): bool
    {
        $covering = $this->covering($person, $this->days->dayOf($at));
        foreach ($covering === [] ? [] : $this->getOwnStatusesAt($covering, $at) as $status) {
            if (in_array($status, self::IN_FORCE, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The facts of each of some memberships, by their row keys: their spans, each by its latest
     * correction, less a span of each term whose dues were given back, once for each line given back
     * (R567, {@see RefundedMembershipTerms}), their plan's grace days, the admins' extensions of their grace (PAY-26,
     * {@see GraceExtensions}), their end and the day they were canceled. The extensions are read in the
     * statement that reads the spans, so they cost no statement of their own.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipDetails>
     */
    #[\Override]
    public function getDetailsByMembership(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $byKey = [];
        foreach ($memberships as $membership) {
            // A membership not yet saved, or changed and not saved, is read as it is given, and never kept.
            if (! $membership->exists || $membership->isDirty()) {
                return $this->readDetails($memberships);
            }
            $byKey[$membership->id] ??= $membership;
        }

        return $this->memo->many(self::class.'::getDetails', array_keys($byKey), fn (array $missing): array => $this->readDetails(array_map(static fn (int $key): Membership => $byKey[$key], $missing)));
    }

    /**
     * The facts of each of some memberships, read ({@see getDetailsByMembership()}).
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipDetails>
     */
    private function readDetails(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $ids = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $timelines = $this->plans->timelines($memberships);
        $planIds = [];
        foreach ($timelines as $timeline) {
            foreach ($timeline as $entry) {
                $planIds[$entry['planKey']] = $entry['planKey'];
            }
        }
        $grace = $this->graceOf(array_values($planIds));
        // The paid spans, and beside them in the same statement the admins' extensions of grace (PAY-26).
        $rows = MembershipPeriod::query()->getQuery()
            ->selectRaw("'period' as row_type, id, membership_id, starts_on, paid_through, null::date as until, null::timestamptz as made_at, recorded_by")
            ->whereIn('membership_id', $ids);
        $beside = $this->extensions->getHistoryQuery($ids);
        if ($beside !== null) {
            $rows->unionAll($beside);
        }
        $periods = [];
        $extensions = [];
        foreach ($rows->orderBy('row_type')->orderBy('id')->get() as $row) {
            if ($row->row_type === GraceExtensions::ROW_TYPE) {
                $extensions[(int) $row->membership_id][] = $this->extensions->readHistoryRow($row);
            } else {
                $periods[] = $row;
            }
        }
        $periodIds = array_map(static fn (object $period): int => (int) $period->id, $periods);
        $corrected = $this->corrections->latest($periodIds);
        $givenBack = [];
        foreach ($this->givenBack->getByMembership($memberships) as $membershipKey => $terms) {
            foreach ($terms as $term) {
                // A first term that waited for a program is given back with no last day, as its span was recorded (MEM-24).
                $key = $term['startsOn'].'/'.($term['paidThrough'] ?? '');
                $givenBack[$membershipKey][$key] = ($givenBack[$membershipKey][$key] ?? 0) + 1;
            }
        }
        $startedOn = $this->firstTermStarts($periods, $corrected, $timelines);
        $spans = [];
        foreach ($periods as $period) {
            $membershipKey = (int) $period->membership_id;
            $periodKey = (int) $period->id;
            $startsOn = (string) $period->starts_on;
            $paidThrough = $period->paid_through === null ? null : (string) $period->paid_through;
            $term = $startsOn.'/'.($paidThrough ?? '');
            if (($givenBack[$membershipKey][$term] ?? 0) > 0) {
                // The span of a term given back no longer counts, the earliest first.
                $givenBack[$membershipKey][$term]--;

                continue;
            }
            // A span its payment recorded with no last day and that no correction ended is a first term that waits for a program (MEM-24).
            $waits = $paidThrough === null && $period->recorded_by === PeriodSource::Payment->value && ! array_key_exists($periodKey, $corrected);
            // A first term that waited covers from the day it started, so the days it waited read pending afterwards too.
            $spans[$membershipKey][] = new PaidSpan($startedOn[$periodKey] ?? $startsOn, array_key_exists($periodKey, $corrected) ? $corrected[$periodKey] : $paidThrough, $waits);
        }
        $details = [];
        foreach ($memberships as $membership) {
            $details[$membership->id] = new MembershipDetails(
                $spans[$membership->id] ?? [],
                self::graceOver($timelines[$membership->id], $grace),
                $membership->ends_on,
                $membership->canceled_at === null ? null : $this->days->dayOf($membership->canceled_at),
                $extensions[$membership->id] ?? [],
            );
        }

        return $details;
    }

    /**
     * The day each first term that waited for a program started, by its span's row key (MEM-24): a span its payment
     * recorded with no last day whose latest correction was written by the program's completion or the limit. The
     * day is worked back from the corrected last day ({@see FirstTerms::startedOn()}); nothing more is stored.
     *
     * @param  list<\stdClass>  $periods  The spans read, with `id`, `membership_id`, `starts_on`, `paid_through` and `recorded_by`.
     * @param  array<int, string>  $corrected  The day each corrected span now ends, by its row key.
     * @param  array<int, non-empty-list<array{from: ?string, planKey: int}>>  $timelines  Each membership's plans over time.
     * @return array<int, string> By the span's row key.
     */
    private function firstTermStarts(array $periods, array $corrected, array $timelines): array
    {
        $started = [];
        foreach ($periods as $period) {
            if ($period->paid_through === null && $period->recorded_by === PeriodSource::Payment->value && array_key_exists((int) $period->id, $corrected)) {
                $started[(int) $period->id] = $period;
            }
        }
        if ($started === []) {
            return [];
        }
        $sources = $this->corrections->latestRecordedBy(array_keys($started));
        $planKeys = [];
        foreach ($started as $periodKey => $period) {
            if (! in_array($sources[$periodKey] ?? null, [PeriodSource::ProgramCompleted, PeriodSource::LimitReached], true)) {
                unset($started[$periodKey]);

                continue;
            }
            $planKeys[$periodKey] = self::planKeyOn($timelines[(int) $period->membership_id] ?? [], $corrected[$periodKey]);
        }
        $plans = $started === [] ? [] : Plan::query()->whereKey(array_values(array_unique(array_filter($planKeys))))->get()->keyBy('id')->all();
        $days = [];
        foreach ($started as $periodKey => $period) {
            $plan = $planKeys[$periodKey] === null ? null : ($plans[$planKeys[$periodKey]] ?? null);
            if ($plan instanceof Plan) {
                $days[$periodKey] = $this->firstTerms->startedOn($plan, $corrected[$periodKey], (string) $period->starts_on);
            }
        }

        return $days;
    }

    /**
     * The plan a membership was on on a day, by its timeline; null for an empty one.
     *
     * @param  list<array{from: ?string, planKey: int}>  $timeline  Its plans over time, the oldest first.
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function planKeyOn(array $timeline, string $day): ?int
    {
        $key = null;
        foreach ($timeline as $entry) {
            if ($entry['from'] === null || $entry['from'] <= $day) {
                $key = $entry['planKey'];
            }
        }

        return $key;
    }

    /**
     * The facts of some memberships as they stood at a moment ({@see MembershipDetails::asOf()}): an
     * extension of grace made after it, earlier the same day included, is left out.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, MembershipDetails>
     */
    private function getDetailsAt(array $memberships, \DateTimeImmutable $at): array
    {
        return array_map(static fn (MembershipDetails $details): MembershipDetails => $details->asOf($at), $this->getDetailsByMembership($memberships));
    }

    /**
     * The standing of each membership that covers each of some people, for that person, at one moment:
     * its own standing, holders' suspensions left out, made pending where a standing condition holds the
     * person for it. The facts are read once for every membership, by the caller, and the conditions are
     * asked once for every person.
     *
     * @param  array<int, list<Membership>>  $covering  The memberships that cover each person, by the people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  array<int, MembershipDetails>  $details  The facts of every membership in `covering`, by row key ({@see getDetailsByMembership()}).
     * @return array{0: array<int, array<int, MembershipStatus>>, 1: array<int, list<int>>} The standings by the people's row keys, then by the memberships'; and the memberships whose first term waits for each person ({@see waitingOn()}).
     */
    private function getPersonalStatusesAt(array $covering, \DateTimeImmutable $at, array $details): array
    {
        $day = $this->days->dayOf($at);
        $placesBegan = $this->households->getMemberSinceDates(array_keys($covering), $day);
        $held = $this->conditions->held(array_values(self::coversOf($covering, $details, $placesBegan)), $at);

        return [self::getPersonalStatusesOn($covering, $day, $details, $placesBegan, $held), self::waitingOn($covering, $day, $details, $placesBegan, $held)];
    }

    /**
     * The memberships that cover each of some people whose paid first term waits for a program on a day, for
     * that person (MEM-24): each stands pending for them only because of it, no standing condition holding them.
     * Everything it decides by is read by the caller.
     *
     * @param  array<int, list<Membership>>  $covering  The memberships that cover each person, by the people's row keys.
     * @param  string  $day  The day of the moment asked about, `Y-m-d`.
     * @param  array<int, MembershipDetails>  $details  The facts of every membership in `covering` as they stood at the moment, by row key.
     * @param  array<int, array<int, string>>  $placesBegan  The day each person first had a place in each household ({@see HouseholdRepository::getMemberSinceDates()}).
     * @param  array<string, true>  $held  The keys of the covers a standing condition holds at pending at the moment.
     * @return array<int, list<int>> The memberships' row keys, by the people's row keys.
     */
    private static function waitingOn(array $covering, string $day, array $details, array $placesBegan, array $held): array
    {
        $waiting = [];
        foreach ($covering as $personKey => $theirs) {
            $waiting[$personKey] = [];
            foreach ($theirs as $membership) {
                $cover = self::coverOf($personKey, $membership, $details[$membership->id], $placesBegan);
                if ($details[$membership->id]->firstTermWaitsOn($day, false, $cover !== null && isset($held[$cover->key()]))) {
                    $waiting[$personKey][] = $membership->id;
                }
            }
        }

        return $waiting;
    }

    /**
     * The cover each membership that covers each of some people gives them, as a standing condition is
     * asked about it, each once ({@see coverOf()}).
     *
     * @param  array<int, list<Membership>>  $covering  The memberships that cover each person, by the people's row keys.
     * @param  array<int, MembershipDetails>  $details  The facts of every membership in `covering`, by row key.
     * @param  array<int, array<int, string>>  $placesBegan  The day each person first had a place in each household ({@see HouseholdRepository::getMemberSinceDates()}).
     * @return array<string, CoverStart> By their keys.
     */
    private static function coversOf(array $covering, array $details, array $placesBegan): array
    {
        $covers = [];
        foreach ($covering as $personKey => $theirs) {
            foreach ($theirs as $membership) {
                $cover = self::coverOf($personKey, $membership, $details[$membership->id], $placesBegan);
                if ($cover !== null) {
                    $covers[$cover->key()] = $cover;
                }
            }
        }

        return $covers;
    }

    /**
     * The standing of each membership that covers each of some people, for that person, on a day: its own
     * standing, holders' suspensions left out, made pending where a standing condition holds the person for
     * it. Everything it decides by is read by the caller.
     *
     * @param  array<int, list<Membership>>  $covering  The memberships that cover each person, by the people's row keys.
     * @param  string  $day  The day of the moment asked about, `Y-m-d`.
     * @param  array<int, MembershipDetails>  $details  The facts of every membership in `covering` as they stood at the moment, by row key.
     * @param  array<int, array<int, string>>  $placesBegan  The day each person first had a place in each household ({@see HouseholdRepository::getMemberSinceDates()}).
     * @param  array<string, true>  $held  The keys of the covers a standing condition holds at pending at the moment.
     * @return array<int, array<int, MembershipStatus>> By the people's row keys, then by the memberships'.
     */
    private static function getPersonalStatusesOn(array $covering, string $day, array $details, array $placesBegan, array $held): array
    {
        $statuses = [];
        foreach ($covering as $personKey => $theirs) {
            $statuses[$personKey] = [];
            foreach ($theirs as $membership) {
                $cover = self::coverOf($personKey, $membership, $details[$membership->id], $placesBegan);
                $statuses[$personKey][$membership->id] = $details[$membership->id]->getStatusOn($day, false, $cover !== null && isset($held[$cover->key()]));
            }
        }

        return $statuses;
    }

    /**
     * The cover a membership gives a person, as a standing condition is asked about it: from the first day
     * of its earliest span, or, for a membership that covers a household, from the day the person first
     * had a place in it where that is later. None while no span is recorded, when it stands pending
     * already, and none for a membership the import source bills, which no condition holds (MIG-25).
     *
     * @param  int  $personKey  The person's row key.
     * @param  Membership  $membership  The membership.
     * @param  MembershipDetails  $details  The membership's facts.
     * @param  array<int, array<int, string>>  $placesBegan  The day each person first had a place in each household, by people then households ({@see HouseholdRepository::getMemberSinceDates()}).
     */
    private static function coverOf(int $personKey, Membership $membership, MembershipDetails $details, array $placesBegan): ?CoverStart
    {
        $startedOn = $details->startedOn();
        if ($startedOn === null || $membership->isInChargeElsewhere()) {
            return null;
        }
        $placeBegan = $membership->household_id === null ? null : ($placesBegan[$personKey][$membership->household_id] ?? null);

        return new CoverStart($personKey, $placeBegan !== null && $placeBegan > $startedOn ? $placeBegan : $startedOn);
    }

    /**
     * A membership's grace periods over the plans it has been on (MEM-7, MEM-17): on each day the grace of
     * the plan it was on that day, so grace for a past day is that day's plan's. Each plan's own history is
     * kept within the days the membership was on it, beginning with the grace that held on the day it moved
     * to it.
     *
     * @param  non-empty-list<array{from: ?string, planKey: int}>  $timeline  Its plans over time, the oldest first.
     * @param  array<int, GracePeriods>  $grace  Each plan's grace periods, by its row key.
     */
    private static function graceOver(array $timeline, array $grace): GracePeriods
    {
        if (count($timeline) === 1) {
            return $grace[$timeline[0]['planKey']] ?? GracePeriods::always(0);
        }
        $periods = [];
        foreach ($timeline as $index => $entry) {
            $planGrace = $grace[$entry['planKey']] ?? GracePeriods::always(0);
            $until = $timeline[$index + 1]['from'] ?? null;
            // A day before every grace on file reads the first plan's first, as it would on that plan alone.
            $periods[] = $entry['from'] === null ? ['from' => '0001-01-01', 'days' => $planGrace->periods[0]['days']] : ['from' => $entry['from'], 'days' => $planGrace->on($entry['from'])];
            foreach ($planGrace->periods as $period) {
                if (($entry['from'] === null || $period['from'] > $entry['from']) && ($until === null || $period['from'] < $until)) {
                    $periods[] = $period;
                }
            }
        }
        usort($periods, static fn (array $one, array $other): int => $one['from'] <=> $other['from']);

        return new GracePeriods($periods);
    }

    /**
     * The grace periods of some plans, by their row keys: each earlier one and the one that applies now,
     * each with the day it began, the oldest first.
     *
     * @param  list<int>  $planIds  The plans' row keys.
     * @return array<int, GracePeriods>
     */
    private function graceOf(array $planIds): array
    {
        $periods = [];
        foreach (PlanGracePeriod::query()->whereIn('plan_id', $planIds)->orderBy('applies_from')->orderBy('id')->get() as $earlier) {
            $periods[$earlier->plan_id][] = ['from' => $earlier->applies_from, 'days' => GracePeriods::daysOf($earlier->grace_period_seconds)];
        }
        $grace = [];
        foreach (Plan::query()->whereIn('id', $planIds)->get() as $plan) {
            $all = [...($periods[$plan->id] ?? []), ['from' => $plan->grace_applies_from, 'days' => $plan->graceDays()]];
            usort($all, static fn (array $one, array $other): int => $one['from'] <=> $other['from']);
            $grace[$plan->id] = new GracePeriods($all);
        }

        return $grace;
    }

    /**
     * Whether each of some people was suspended at a moment, by their row keys, as the people part
     * answers it.
     *
     * @param  list<int>  $personIds  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool>
     */
    public function suspendedAt(array $personIds, \DateTimeImmutable $at): array
    {
        $suspended = array_fill_keys($personIds, false);
        foreach ($this->suspensions->listSuspendedAt(array_values(array_unique($personIds)), $at) as $personId) {
            $suspended[$personId] = true;
        }

        return $suspended;
    }

    /**
     * A person's standing from the memberships that cover them, the one rule a person's read and a list
     * both use (MEM-6, MEM-10): the best of those memberships' standings for the person, the later of two
     * that rank the same, and suspended whenever the person is, whatever those say. The paid-through day
     * is that of the membership the standing comes from, from the same facts (MEM-6). Each membership is
     * given beside it with its standing for the person.
     *
     * @param  list<Membership>  $covering  The memberships that cover the person, in row-key order.
     * @param  array<int, MembershipStatus>  $own  Each one's standing for the person, by row key: its own, made
     *                                             pending where a standing condition holds the person for it.
     * @param  bool  $suspended  Whether the person is suspended at the moment asked about.
     * @param  array<int, MembershipDetails>  $details  The facts of the memberships in `covering`, by row key.
     * @param  list<int>  $waiting  The memberships in `covering` whose paid first term waits for the person ({@see waitingOn()}).
     */
    private static function getStatusFrom(array $covering, array $own, bool $suspended, array $details, array $waiting): PersonStatus
    {
        $best = null;
        $bestStatus = null;
        $each = [];
        foreach ($covering as $membership) {
            $status = $own[$membership->id];
            $each[] = ['membership' => $membership, 'status' => $status];
            if ($bestStatus === null || $status->rank() >= $bestStatus->rank()) {
                [$best, $bestStatus] = [$membership, $status];
            }
        }

        $status = $suspended ? MembershipStatus::Suspended : $bestStatus;

        return new PersonStatus($status, $best, $best === null ? null : $details[$best->id]->paidThrough(), $each, $status === MembershipStatus::Pending && $waiting !== []);
    }

    /**
     * The memberships that cover a person on a day, as {@see coveringEach()} answers for one.
     *
     * @param  Person  $person  The person.
     * @param  string  $day  The day, `Y-m-d`.
     * @return list<Membership>
     */
    private function covering(Person $person, string $day): array
    {
        $read = fn (): array => $this->coveringEach([$person->id], $day)[$person->id];

        return $person->exists ? $this->memo->one(self::class.'::covering', $person->id.'/'.$day, $read) : $read();
    }

    /**
     * The memberships that cover each of some people on a day, by the people's row keys: those of one
     * person they hold, and those that cover a household they were in on that day. A membership that
     * covers a household belongs to the household (R207): it reaches a person only through their place in
     * it on the day asked, its holder's and its payer's places included, so one who has left it stands
     * through it no more and nothing is re-homed. {@see covers()} is the one test of it, for a list as for
     * one person.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array<int, list<Membership>>
     */
    private function coveringEach(array $personKeys, string $day): array
    {
        return $this->coveringOnDays([['personKeys' => $personKeys, 'day' => $day]])[0];
    }

    /**
     * The memberships that cover each of some people on each of some days, as {@see coveringEach()}
     * answers for one day: the households they were in on each day and the memberships of them all, each
     * read once for every day asked.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked about on each day, `Y-m-d`.
     * @return list<array<int, list<Membership>>> In the order asked, by the people's row keys.
     */
    private function coveringOnDays(array $asked): array
    {
        $householdKeys = $this->households->getHouseholdKeysOnDates($asked);
        $personKeys = array_values(array_unique(array_merge([], ...array_map(static fn (array $one): array => $one['personKeys'], $asked))));
        $allHouseholds = array_values(array_unique(array_merge([], ...array_map(static fn (array $theirs): array => array_merge([], ...array_values($theirs)), $householdKeys))));
        /** @var list<Membership> $memberships */
        $memberships = $personKeys === [] ? [] : array_values(Membership::query()
            ->where(static function (Builder $query) use ($personKeys, $allHouseholds): void {
                $query->where(static fn (Builder $own): Builder => $own->whereIn('person_id', $personKeys)->whereNull('household_id'));
                if ($allHouseholds !== []) {
                    $query->orWhereIn('household_id', $allHouseholds);
                }
            })
            ->orderBy('id')->get()->all());
        $covering = [];
        foreach ($asked as $position => $one) {
            $covering[$position] = [];
            foreach ($one['personKeys'] as $personKey) {
                $covering[$position][$personKey] = array_values(array_filter($memberships, static fn (Membership $membership): bool => self::covers($membership, $personKey, $householdKeys[$position][$personKey] ?? [])));
            }
        }

        return array_values($covering);
    }

    /**
     * Whether a membership covers a person, given the households they were in on the day asked: one of
     * one person covers its holder, and one that covers a household covers whoever had a place in it
     * then, and nobody else, its holder included.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $householdKeys  The households they were in on the day, by row key.
     */
    private static function covers(Membership $membership, int $personKey, array $householdKeys): bool
    {
        return $membership->household_id === null ? $membership->person_id === $personKey : in_array($membership->household_id, $householdKeys, true);
    }
}
