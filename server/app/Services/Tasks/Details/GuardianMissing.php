<?php

declare(strict_types=1);

namespace App\Services\Tasks\Details;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Memberships\Membership;
use App\Models\People\Guardianship;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The tasks of the guardian missing task list (docs/design.md QUE-3, AGE-8, AGE-9): each member under 18 as
 * {@see Minors} decides it, by the date of birth, else the age saved on them, else the band a plan added
 * them as, who has no guardian on record. A member is a person a membership covers now,
 * as holder or through a household, that has not ended, whatever its standing, as the memberships part
 * answers it: a young person on record who is no member, or whose membership has ended, is not listed
 * (a child who comes to a session is caught by the agreements it asks). A person leaves the task list when a
 * guardian is added, when they are no longer under 18, when their membership ends, and when they are
 * merged into another record. A person with no age on record is not assumed to be young.
 *
 * The fact is taken to hold since the latest of: the person was recorded, they last lost a guardian, as
 * the audit trail records the guardianship's removal, and the newest membership that covers them as
 * holder or through the household they are in today began to cover them: when it was made, or for a
 * household's membership when their place there was recorded, if that is later. So a child recorded
 * before they became a member is a new task when they become one, by their own membership or by a place
 * in a household whose membership is older (R105), and an assignment made before is not carried over.
 *
 * Every read costs the same however many young people there are (the API's rule that every list has a
 * limit on what one call costs): the young people, their standings, the guardianships they lost, their
 * households and the memberships that cover them are each read once for them all. Only a person the
 * memberships part answers as suspended is asked again alone, since a suspension says nothing of
 * whether a membership covers them.
 */
final readonly class GuardianMissing implements TaskListReader
{
    /**
     * @param  PersonAges  $ages  Today, in the organization's days.
     * @param  Minors  $minors  Says who is under 18.
     * @param  AuditReader  $trail  When a person last lost a guardian.
     * @param  MembershipStatuses  $statuses  Says who is a member now.
     * @param  HouseholdRepository  $households  The households people are in today.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private PersonAges $ages,
        private Minors $minors,
        private AuditReader $trail,
        private MembershipStatuses $statuses,
        private HouseholdRepository $households,
        private ClockInterface $clock,
    ) {}

    /**
     * Every member under 18 with no guardian on record.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->young()->orderBy('id')->get()->all()));
    }

    /**
     * How many members under 18 have no guardian on record.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->list());
    }

    /**
     * One person, while they are a member under 18 with no guardian on record.
     *
     * @param  PublicId  $recordId  The person's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->young()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The unmerged people who may be under 18 with no guardian on record.
     *
     * @return Builder<Person>
     */
    private function young(): Builder
    {
        return $this->minors->scopeMaybeUnder18(Person::query())
            ->whereNull('merged_into_person_id')
            ->whereNotExists(static function (QueryBuilder $guardians): void {
                $guardians->selectRaw('1')->from('guardianships')->whereColumn('guardianships.person_id', 'people.id');
            });
    }

    /**
     * The tasks of those of some young people who are members under 18.
     *
     * @param  list<Person>  $people  The people.
     * @return list<TaskDetails>
     */
    private function getDetails(array $people): array
    {
        $ages = $this->minors->getAgesOnRecordByPerson($people);
        $now = $this->clock->now();
        $members = $this->membersOf(array_values(array_filter($people, fn (Person $person): bool => $this->minors->isUnder18OnDate($ages[$person->id], $now))));
        $lostGuardians = $this->trail->lastRemovalsReferring((new Guardianship)->getAuditRecordType(), 'personId', array_map(static fn (Person $person): string => $person->public_id, $members));
        $joined = $this->coveredSince($members);
        $items = [];
        foreach ($members as $person) {
            $since = $person->created_at;
            foreach ([$lostGuardians[$person->public_id] ?? null, $joined[$person->id] ?? null] as $later) {
                if ($later !== null && $later->greaterThan($since)) {
                    $since = $later;
                }
            }
            $items[] = new TaskDetails(TaskRecordType::Person, $person->publicId(), $person, $since->toDateTimeImmutable());
        }

        return $items;
    }

    /**
     * Those of some people a membership that has not ended covers now, as the memberships part answers
     * for them all at once.
     *
     * @param  list<Person>  $people  The people.
     * @return list<Person>
     */
    private function membersOf(array $people): array
    {
        $statuses = $this->statuses->getStatusesNow($people);

        return array_values(array_filter($people, function (Person $person) use ($statuses): bool {
            $status = $statuses[$person->id] ?? null;
            if ($status === MembershipStatus::Suspended) {
                $membership = $this->statuses->getStatusNow($person)->membership;

                return $membership !== null && $this->statuses->getMembershipStatusAt($membership, $this->clock->now()) !== MembershipStatus::Ended;
            }

            return $status !== null && $status !== MembershipStatus::Ended;
        }));
    }

    /**
     * Since when each person has been covered: for each membership that covers them, one they hold or
     * one of a household they are in today, the later of when it was made and when their place in that
     * household was recorded, and of those the newest. So a child given a place in a household whose
     * membership is older is covered from the place.
     *
     * @param  list<Person>  $people  The people, each a member now.
     * @return array<int, CarbonImmutable> By the people's row keys.
     */
    private function coveredSince(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $personKeys = array_map(static fn (Person $person): int => $person->id, $people);
        $households = $this->households->getHouseholdKeysOnDate($personKeys, $this->ages->today()->format('Y-m-d'));
        $householdKeys = array_values(array_unique(array_merge(...array_values($households))));
        $memberships = Membership::query()
            ->where(static function (Builder $query) use ($personKeys, $householdKeys): void {
                $query->whereIn('person_id', $personKeys);
                if ($householdKeys !== []) {
                    $query->orWhereIn('household_id', $householdKeys);
                }
            })
            ->get(['person_id', 'household_id', 'created_at']);
        $placed = [];
        if ($householdKeys !== []) {
            foreach (HouseholdMember::query()->whereIn('person_id', $personKeys)->whereIn('household_id', $householdKeys)->whereNull('last_day')->get(['person_id', 'household_id', 'created_at']) as $place) {
                $placed[$place->person_id][$place->household_id] = $place->created_at;
            }
        }
        $since = [];
        foreach ($personKeys as $personKey) {
            foreach ($memberships as $membership) {
                $covers = $membership->person_id === $personKey || ($membership->household_id !== null && in_array($membership->household_id, $households[$personKey] ?? [], true));
                if (! $covers) {
                    continue;
                }
                $from = $membership->created_at;
                $place = $membership->household_id === null ? null : ($placed[$personKey][$membership->household_id] ?? null);
                if ($place !== null && $place->greaterThan($from)) {
                    $from = $place;
                }
                if (! isset($since[$personKey]) || $from->greaterThan($since[$personKey])) {
                    $since[$personKey] = $from;
                }
            }
        }

        return $since;
    }
}
