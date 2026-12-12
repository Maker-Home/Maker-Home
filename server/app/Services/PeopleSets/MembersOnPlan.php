<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Contracts\PeopleSets\PeopleSetOfStatus;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipPlans;
use App\Support\Memberships\PersonStatus;
use Psr\Clock\ClockInterface;

/**
 * The members on one plan (docs/design.md MEM-3, MEM-6): a person whose standing at the moment comes
 * from a membership on the plan, as holder or as one of the household it covers, and is good or in
 * grace. A person's standing comes from the best of the memberships that cover them, so a person with
 * two is on the plan of that one. A plan that is not on record holds nobody.
 */
final readonly class MembersOnPlan implements PeopleSetOfRecords, PeopleSetOfStatus
{
    /**
     * @param  StandingPeopleReader  $standing  Where people stand.
     * @param  HouseholdRepository  $households  Who is in a household a membership covers.
     * @param  ClockInterface  $clock  The time now, for the people on the plan now.
     * @param  MembershipPlans  $plans  The plan each membership is on today.
     */
    public function __construct(
        private StandingPeopleReader $standing,
        private HouseholdRepository $households,
        private ClockInterface $clock,
        private MembershipPlans $plans,
    ) {}

    /**
     * The set of members on a plan.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::OnPlan;
    }

    /**
     * Whether the person is a member at the moment through a membership on the plan.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The plan's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $plan = $this->plan($recordId);

        return $plan !== null && $this->onPlan($person, $plan, $at);
    }

    /**
     * Which of some plans the person is a member on at the moment, as {@see contains()} answers it for one: at most
     * one, the plan of the membership that makes them a member, their standing read once.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The plans' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        if ($recordIds === []) {
            return [];
        }

        return array_values(array_filter($this->listRecordsForStatus($this->standing->at($person, $at), $recordIds), static fn (?string $id): bool => $id !== null));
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
        return $this->standing->at($person, $at);
    }

    /**
     * Of some plans, the one a person who stands so is a member on: at most one, the plan of the membership that
     * makes them a member.
     *
     * @param  PersonStatus  $standing  Where the person stands.
     * @param  list<?string>  $recordIds  The plans' public ids.
     * @return list<?string>
     */
    #[\Override]
    public function listRecordsForStatus(PersonStatus $standing, array $recordIds): array
    {
        if ($recordIds === [] || ! ($standing->standing?->isMember() ?? false) || $standing->membership === null) {
            return [];
        }
        $plan = $this->plans->now($standing->membership);

        return in_array($plan->public_id, $recordIds, true) ? [$plan->public_id] : [];
    }

    /**
     * The set is chosen with a plan that is on record.
     *
     * @param  ?string  $recordId  The plan's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        return $this->plan($recordId) !== null;
    }

    /**
     * Everyone on the plan now: the holders of its memberships and the people of the households they
     * cover, each that the plan makes a member now.
     *
     * @param  ?string  $recordId  The plan's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $plan = $this->plan($recordId);
        if ($plan === null) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $candidates = [];
        foreach ($this->plans->whereOnPlanNow(Membership::query(), [$plan->id])->orderBy('id')->get() as $membership) {
            $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
            $covered = $household === null ? Person::query()->whereKey($membership->person_id)->get()->all() : $this->households->getPeople($household);
            foreach ($covered as $person) {
                $candidates[$person->id] = $person;
            }
        }
        ksort($candidates);

        return array_values(array_filter($candidates, fn (Person $person): bool => $person->merged_into_person_id === null && $this->onPlan($person, $plan, $now)));
    }

    /**
     * Whether the person's standing at a moment comes from a membership on the plan, and makes them a member.
     *
     * @param  Person  $person  The person.
     * @param  Plan  $plan  The plan.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function onPlan(Person $person, Plan $plan, \DateTimeImmutable $at): bool
    {
        $standing = $this->standing->at($person, $at);

        return ($standing->standing?->isMember() ?? false) && $standing->membership !== null && $this->plans->now($standing->membership)->id === $plan->id;
    }

    /**
     * The names of the plans some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The plans' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Plan::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * The plan a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The plan's public id.
     */
    private function plan(?string $recordId): ?Plan
    {
        return $recordId === null ? null : Plan::query()->where('public_id', $recordId)->first();
    }
}
