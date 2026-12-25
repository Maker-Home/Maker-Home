<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantReader;
use App\Support\Notifications\NotificationEntry;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * The roles a notification to a role tells, and who holds them (NTF-1, NTF-5, P13, PRM-3):
 * the roles still in use made as the starting roles the entry names, found by their starting key, which
 * a rename does not change, and everyone whose holding of one of them counts now. A suspended holder is
 * told nothing, since a role gives a suspended person nothing, and nor is a record merged into another.
 * Admin notices go to roles and never to one named person. Who is told where the roles reach nobody is
 * the receivers' to decide ({@see Receivers\RoleHoldersOfEntry}), and the system admins they turn to are
 * answered here by the same rules.
 */
final readonly class NotificationRoles
{
    /**
     * @param  RoleGrantReader  $grants  The roles in use and the holdings that count.
     * @param  SuspensionRepository  $suspensions  Who is suspended.
     */
    public function __construct(
        private RoleGrantReader $grants,
        private SuspensionRepository $suspensions,
    ) {}

    /**
     * The ids of the roles it tells, in the order they were made.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<PublicId>
     */
    public function roleIdsOf(NotificationEntry $entry): array
    {
        return $this->roleIdsOfEach([$entry])[$entry->key];
    }

    /**
     * The ids of the roles each of some notifications tells, in the order they were made, as {@see roleIdsOf()}
     * answers one: the roles read once for them all.
     *
     * @param  list<NotificationEntry>  $entries  The notifications.
     * @return array<string, list<PublicId>> By the notification's key.
     */
    public function roleIdsOfEach(array $entries): array
    {
        $keys = array_values(array_unique(array_merge(...array_map(static fn (NotificationEntry $entry): array => $entry->startingRoleKeys, $entries))));
        /** @var list<Role> $roles */
        $roles = $keys === [] ? [] : array_values($this->grants->inUse()->whereIn('starting_key', $keys)->orderBy('id')->get()->all());
        $answers = [];
        foreach ($entries as $entry) {
            $answers[$entry->key] = array_values(array_map(
                static fn (Role $role): PublicId => $role->publicId(),
                array_filter($roles, static fn (Role $role): bool => in_array($role->starting_key, $entry->startingRoleKeys, true)),
            ));
        }

        return $answers;
    }

    /**
     * Everyone who holds one of the roles it tells now, each once, in the order they were recorded.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<Person>
     */
    public function holdersOf(NotificationEntry $entry): array
    {
        return $this->holdersOfRoles($entry->startingRoleKeys);
    }

    /**
     * Everyone who holds now one of the roles in use made as some starting roles, each once, in the order
     * they were recorded: for a part that tells a role by itself, with no hook.
     *
     * @param  list<string>  $startingRoleKeys  The starting roles' keys.
     * @return list<Person>
     */
    public function holdersOfRoles(array $startingRoleKeys): array
    {
        if ($startingRoleKeys === []) {
            return [];
        }
        $roleKeys = $this->grants->inUse()->whereIn('starting_key', $startingRoleKeys)->pluck('id')->all();
        if ($roleKeys === []) {
            return [];
        }
        $personKeys = array_values(array_map('intval', $this->grants->queryWholeGrants()->whereIn('role_id', $roleKeys)->pluck('person_id')->all()));

        return $this->counting($personKeys);
    }

    /**
     * Everyone who holds the global admin permission through a role now, each once, in the order they were
     * recorded: whom a notice to a role turns to when its roles reach nobody else (NTF-5).
     *
     * @return list<Person>
     */
    public function systemAdmins(): array
    {
        return $this->counting(array_map(static fn (PermissionHolderGrants $holderGrants): int => $holderGrants->person->id, $this->grants->listHolders(Permission::SystemGlobalAdmin)));
    }

    /**
     * Which notices to a role a person is told now, as a test of each: one whose roles they hold, by a whole
     * holding of a role in use made as one of its starting roles, and every one where a role gives them the
     * global admin permission, since a notice to a role turns to the system admins when its roles reach
     * nobody else, and three are sent to them alone (NTF-5). Whom the list of a person's choices
     * gives a role's notice to (NTF-3, POR-9).
     *
     * @param  Person  $person  The person.
     * @return \Closure(NotificationEntry): bool
     */
    public function toldTo(Person $person): \Closure
    {
        $grants = $this->grants->of($person->id);
        if ($grants->isGrantedByRole(Permission::SystemGlobalAdmin)) {
            return static fn (NotificationEntry $entry): bool => true;
        }
        $held = array_values(array_filter(array_map(static fn (Role $role): ?string => $role->starting_key, $grants->listWholeRoles()), is_string(...)));

        return static fn (NotificationEntry $entry): bool => array_intersect($entry->startingRoleKeys, $held) !== [];
    }

    /**
     * The system admins of {@see systemAdmins()}, each with the moment their holding began: the earliest
     * given of the holdings of theirs that count now and give the global admin permission. So a daily
     * summary about a day is handed only to a person who held the role before that day ended (SEC-28).
     *
     * @return list<array{person: Person, since: CarbonImmutable}>
     */
    public function systemAdminsWithStart(): array
    {
        $grants = $this->grants->listHolders(Permission::SystemGlobalAdmin);
        $since = [];
        foreach ($grants as $holderGrants) {
            $roleKeys = array_map(static fn (Role $role): int => $role->id, $holderGrants->roles);
            $first = $this->grants->current()->where('person_id', $holderGrants->person->id)->whereIn('role_id', $roleKeys)->orderBy('created_at')->first();
            if ($first instanceof RoleGrant) {
                $since[$holderGrants->person->id] = $first->created_at;
            }
        }
        $admins = [];
        foreach ($this->counting(array_keys($since)) as $person) {
            $admins[] = ['person' => $person, 'since' => $since[$person->id]];
        }

        return $admins;
    }

    /**
     * The people of the row keys given who are told: not merged into another record and not suspended.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<Person>
     */
    private function counting(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $people = Person::query()->whereIn('id', array_values(array_unique($personKeys)))->whereNull('merged_into_person_id')->orderBy('id')->get()->all();

        return array_values(array_filter($people, fn (Person $person): bool => ! $this->suspensions->isSuspended($person)));
    }
}
