<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The holders of one role (docs/design.md PRM-4, PRM-6): a person whose holding of it counts at the
 * moment, given by then and not yet at its end, of a role not yet retired, and whose role's needed
 * certifications counted for them that day (PRM-7). A holding that carries a limit is a holding of the
 * role all the same. A role that is not on record holds nobody.
 */
final readonly class RoleHolders implements PeopleSetOfRecords
{
    /**
     * @param  RoleGrantReader  $holdings  The holdings that count now, and the condition of a role's needed certifications.
     * @param  MembershipDays  $days  The organization's day of the moment asked about.
     */
    public function __construct(
        private RoleGrantReader $holdings,
        private MembershipDays $days,
    ) {}

    /**
     * The set of a role's holders.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::RoleHolders;
    }

    /**
     * Whether the person held the role at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The role's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $role = $this->role($recordId);
        if ($role === null) {
            return false;
        }
        $moment = CarbonImmutable::instance($at)->utc();
        if ($role->retired_at !== null && ! $role->retired_at->greaterThan($moment)) {
            return false;
        }
        $when = $moment->format(Role::MOMENT_FORMAT);

        $held = RoleGrant::query()->where('person_id', $person->id)->where('role_id', $role->id)->where('created_at', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $when);
            });

        return $this->holdings->meetingNeeds($held, $this->days->dayOf($moment))->exists();
    }

    /**
     * Which of some roles the person held at the moment, as {@see contains()} answers it for one: the roles read in
     * one statement and the person's grants of them in one more.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The roles' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        if ($recordIds === []) {
            return [];
        }
        $moment = CarbonImmutable::instance($at)->utc();
        $live = [];
        foreach (Role::query()->whereIn('public_id', $recordIds)->get(['id', 'public_id', 'retired_at']) as $role) {
            if ($role->retired_at === null || $role->retired_at->greaterThan($moment)) {
                $live[$role->id] = $role->public_id;
            }
        }
        if ($live === []) {
            return [];
        }
        $when = $moment->format(Role::MOMENT_FORMAT);
        $held = RoleGrant::query()->where('person_id', $person->id)->whereIn('role_id', array_keys($live))->where('created_at', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $when);
            });

        return array_values(array_map(static fn (mixed $roleKey): string => $live[(int) $roleKey], $this->holdings->meetingNeeds($held, $this->days->dayOf($moment))->distinct()->pluck('role_id')->all()));
    }

    /**
     * The set is chosen with a role that is on record and not retired.
     *
     * @param  ?string  $recordId  The role's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        $role = $this->role($recordId);

        return $role !== null && $role->retired_at === null;
    }

    /**
     * Everyone who holds the role now.
     *
     * @param  ?string  $recordId  The role's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $role = $this->role($recordId);
        if ($role === null) {
            return [];
        }

        return array_values(Person::query()->whereIn('id', $this->holdings->wholeHoldings()->where('role_id', $role->id)->select('person_id'))->orderBy('id')->get()->all());
    }

    /**
     * The names of the roles some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The roles' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Role::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * The role a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The role's public id.
     */
    private function role(?string $recordId): ?Role
    {
        return $recordId === null ? null : Role::query()->where('public_id', $recordId)->first();
    }
}
