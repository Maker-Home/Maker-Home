<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Households;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPause;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\PaidSpan;
use App\Support\Memberships\PauseSpan;
use App\Support\Memberships\PersonStanding;
use Illuminate\Database\Eloquent\Builder;

/**
 * Standing, derived when it is asked and never stored (docs/design.md MEM-6, P6): it reads a
 * membership's facts, hands them to {@see MembershipFacts}, the one function that decides, and asks the
 * people part's suspension rows whether the holder was suspended at the moment asked about (MEM-10).
 *
 * The facts of many memberships are read together, a few queries for a whole page, so a list derives
 * every row's standing at once. Suspensions are read from their rows for the moment asked, past or now,
 * as the people part writes them: a suspension holds from its start until its end or its lifting. A
 * family membership covers the people of its household as the household stands now.
 *
 * A pause makes a day it covers paused, and in this phase does nothing else: it does not move the
 * paid-through day, so the days paid for that fall inside a pause are not given back after it. What
 * resuming after a pause costs, and so how far the paid days then reach, is the billing phase's to work
 * out, with the one proration every change of a term uses (PAY-43); it is never worked out here.
 */
final readonly class StandingService implements MembershipStandings
{
    /**
     * @param  MembershipDays  $days  The organization's days and the time now.
     * @param  Households  $households  The household a person is in.
     */
    public function __construct(
        private MembershipDays $days,
        private Households $households,
    ) {}

    /**
     * Where a membership stands at a moment.
     *
     * @param  Membership  $membership  The membership.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function membershipAt(Membership $membership, \DateTimeImmutable $at): Standing
    {
        return $this->standingsAt([$membership], $at)[$membership->id];
    }

    /**
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function personAt(Person $person, \DateTimeImmutable $at): PersonStanding
    {
        $memberships = $this->covering($person);
        $facts = $this->factsOf($memberships);
        $day = $this->days->dayOf($at);
        $best = null;
        $bestStanding = null;
        foreach ($memberships as $membership) {
            $standing = $facts[$membership->id]->standingOn($day, false);
            if ($bestStanding === null || $standing->rank() >= $bestStanding->rank()) {
                [$best, $bestStanding] = [$membership, $standing];
            }
        }
        if ($this->suspendedAt([$person->id], $at)[$person->id]) {
            return new PersonStanding(Standing::Suspended, $best);
        }

        return new PersonStanding($bestStanding, $best);
    }

    /**
     * Where a person stands on a day.
     *
     * @param  Person  $person  The person.
     * @param  string  $day  The day, `Y-m-d`.
     */
    #[\Override]
    public function personOn(Person $person, string $day): PersonStanding
    {
        return $this->personAt($person, $this->days->momentOf($day));
    }

    /**
     * Where a person stands now.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function personNow(Person $person): PersonStanding
    {
        return $this->personAt($person, $this->days->now());
    }

    /**
     * The standing of each of some memberships at one moment, by their row keys.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, Standing>
     */
    public function standingsAt(array $memberships, \DateTimeImmutable $at): array
    {
        $facts = $this->factsOf($memberships);
        $suspended = $this->suspendedAt(array_map(static fn (Membership $membership): int => $membership->person_id, $memberships), $at);
        $day = $this->days->dayOf($at);
        $standings = [];
        foreach ($memberships as $membership) {
            $standings[$membership->id] = $facts[$membership->id]->standingOn($day, $suspended[$membership->person_id]);
        }

        return $standings;
    }

    /**
     * The facts of each of some memberships, by their row keys: their spans, their pauses, their plan's
     * grace days, their end and the day they were canceled.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipFacts>
     */
    public function factsOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $ids = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $planIds = array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->plan_id, $memberships)));
        $graceDays = [];
        foreach (Plan::query()->whereIn('id', $planIds)->get() as $plan) {
            $graceDays[$plan->id] = $plan->graceDays();
        }
        $spans = [];
        foreach (MembershipPeriod::query()->whereIn('membership_id', $ids)->orderBy('id')->get() as $period) {
            $spans[$period->membership_id][] = new PaidSpan($period->starts_on, $period->paid_through);
        }
        $pauses = [];
        foreach (MembershipPause::query()->whereIn('membership_id', $ids)->orderBy('id')->get() as $pause) {
            $pauses[$pause->membership_id][] = new PauseSpan($pause->starts_on, $pause->resumes_on);
        }
        $facts = [];
        foreach ($memberships as $membership) {
            $facts[$membership->id] = new MembershipFacts(
                $spans[$membership->id] ?? [],
                $pauses[$membership->id] ?? [],
                $graceDays[$membership->plan_id] ?? 0,
                $membership->ends_on,
                $membership->canceled_at === null ? null : $this->days->dayOf($membership->canceled_at),
            );
        }

        return $facts;
    }

    /**
     * Whether each of some people was suspended at a moment, by their row keys: a suspension holds from
     * its start until its end, the moment it was lifted included as no longer held.
     *
     * @param  list<int>  $personIds  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool>
     */
    public function suspendedAt(array $personIds, \DateTimeImmutable $at): array
    {
        $suspended = array_fill_keys($personIds, false);
        if ($personIds === []) {
            return $suspended;
        }
        $moment = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $held = Suspension::query()->whereIn('person_id', array_values(array_unique($personIds)))
            ->where('starts_at', '<=', $moment)
            ->where(static function (Builder $query) use ($moment): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $moment);
            })
            ->pluck('person_id');
        foreach ($held as $personId) {
            $suspended[(int) $personId] = true;
        }

        return $suspended;
    }

    /**
     * The memberships that cover a person: those they hold, and those that cover their household.
     *
     * @param  Person  $person  The person.
     * @return list<Membership>
     */
    private function covering(Person $person): array
    {
        $household = $this->households->of($person);

        return array_values(Membership::query()
            ->where(static function (Builder $query) use ($person, $household): void {
                $query->where('person_id', $person->id);
                if ($household !== null) {
                    $query->orWhere('household_id', $household->id);
                }
            })
            ->orderBy('id')->get()->all());
    }
}
