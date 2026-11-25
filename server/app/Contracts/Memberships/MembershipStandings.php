<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\PersonStanding;

/**
 * Standing, derived and never stored (docs/design.md MEM-6, MEM-17, P6): the one answer to where a
 * membership, or a person, stands at a moment, from the membership's paid spans, its plan's
 * grace period and the people part's suspensions. The same function answers for now, for a moment past
 * and for one to come, and nothing records or caches what it answered. The day of a moment is the
 * organization's. A moment is answered from what held on its day: the grace the plan had then, the
 * people in a covered household then, and the suspensions that held then.
 */
interface MembershipStandings
{
    /**
     * Where a membership stands at a moment: suspended while its holder is.
     *
     * @param  Membership  $membership  The membership.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function membershipAt(Membership $membership, \DateTimeImmutable $at): Standing;

    /**
     * Where each of some memberships stands at a moment as a membership, its holder's suspension left
     * out: the one answer to whether a membership has ended. One that is good or in grace has
     * not; one that is lapsed or ended has, whether or not its holder is suspended.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, Standing> By the memberships' row keys.
     */
    public function ownStandingsAt(array $memberships, \DateTimeImmutable $at): array;

    /**
     * Whether a membership that covers a person at a moment, as holder or through a household they were in
     * that day, is pending, good or in grace as a membership, its holder's suspension left out: the one
     * answer to whether the person is a member already, which keeps them from joining again and from being
     * assigned another membership (MEM-4, MEM-11). One that lapsed or ended does not.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function coveredInForceAt(Person $person, \DateTimeImmutable $at): bool;

    /**
     * The facts of each of some memberships, which {@see MembershipFacts} decides from: their spans,
     * each by its latest correction, their plan's grace, their end and the day they were
     * canceled. The last day a membership was paid for is its facts' {@see MembershipFacts::paidThrough()}.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipFacts> By the memberships' row keys.
     */
    public function factsOf(array $memberships): array;

    /**
     * Where a person stands at a moment: the best standing of the memberships that cover them, as
     * holder or through a household they were in that day which a family membership covers, and
     * suspended while they are.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function personAt(Person $person, \DateTimeImmutable $at): PersonStanding;

    /**
     * Where a person stands on a day: at this moment for today, otherwise at the last moment of the day.
     *
     * @param  Person  $person  The person.
     * @param  string  $day  The day, `Y-m-d`, in the organization's time zone.
     */
    public function personOn(Person $person, string $day): PersonStanding;

    /**
     * Where a person stands now.
     *
     * @param  Person  $person  The person.
     */
    public function personNow(Person $person): PersonStanding;

    /**
     * Where each of some people stands now, as {@see personNow()} answers for one, in a few reads for
     * them all (a page of a list): the people's places, the memberships that cover them, those
     * memberships' facts and the suspensions are each read once. The memberships that cover a person
     * are those of one person they hold, and those that cover a household they have a place in today,
     * in the organization's time zone; a membership that covers a household never counts for its holder
     * or its payer through being either, only through a place in it (R207), so one who has left a
     * household stands through its membership on their last day and not after. Of those, the best
     * standing as a membership counts, leaving holders' suspensions out, and a person suspended now
     * stands suspended whatever covers them.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?Standing> By the people's row keys; null for one no membership covers and
     *                               who is not suspended.
     */
    public function peopleNow(array $people): array;

    /**
     * Where each of some people stands now, whole, as {@see personNow()} answers for one: the standing,
     * the membership it comes from and that membership's paid-through day, in the same few reads for
     * them all that {@see peopleNow()} makes.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, PersonStanding> By the people's row keys.
     */
    public function peopleStandingsNow(array $people): array;

    /**
     * Where each of some people stood at a moment, as {@see personAt()} answers for one, in the same few
     * reads for them all that {@see peopleNow()} makes: a list of people for a past day reads its
     * standings a batch at a time.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, ?Standing> By the people's row keys; null for one no membership covered and who
     *                               was not suspended then.
     */
    public function peopleAt(array $people, \DateTimeImmutable $at): array;

    /**
     * Where each of some people stood at a moment, whole, as {@see personAt()} answers for one: the
     * standing, the membership it came from and that membership's paid-through day, in the same few reads
     * for them all that {@see peopleAt()} makes, of which it is the whole answer.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, PersonStanding> By the people's row keys.
     */
    public function peopleStandingsAt(array $people, \DateTimeImmutable $at): array;

    /**
     * Where each of some people stood at each of some moments, as {@see peopleAt()} answers for one
     * moment, in a number of reads that does not grow with the moments or the people: each moment asked
     * with the people asked about at it.
     *
     * @param  list<array{people: list<Person>, at: \DateTimeImmutable}>  $asked  The people asked about at each moment.
     * @return list<array<int, ?Standing>> In the order asked: by the people's row keys; null for one no membership covered and who was not suspended then.
     */
    public function peopleAtMoments(array $asked): array;

    /**
     * The plan a household's account is on now (MEM-2, D187): the plan of the membership that covers
     * the household and stands best now, the newest among equals. A membership that has ended covers it
     * no longer.
     *
     * @param  Household  $household  The household.
     * @return ?Plan The plan; null where no membership covers the household now.
     */
    public function householdPlanNow(Household $household): ?Plan;
}
