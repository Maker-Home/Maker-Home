<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Support\Notifications\NotificationEntry;
use App\Support\Permissions\PermissionHolding;
use App\Support\PublicId;

/**
 * The roles a notification to a role tells, and who holds them (docs/design.md NTF-1, NTF-5, P13, R108):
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
     * @param  RoleHoldings  $holdings  The roles in use and the holdings that count.
     * @param  Suspensions  $suspensions  Who is suspended.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
    ) {}

    /**
     * The ids of the roles it tells, in the order they were made.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<PublicId>
     */
    public function roleIdsOf(NotificationEntry $entry): array
    {
        if ($entry->startingRoleKeys === []) {
            return [];
        }

        return array_values(array_map(
            static fn (Role $role): PublicId => $role->publicId(),
            $this->holdings->inUse()->whereIn('starting_key', $entry->startingRoleKeys)->orderBy('id')->get()->all(),
        ));
    }

    /**
     * Everyone who holds one of the roles it tells now, each once, in the order they were recorded.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @return list<Person>
     */
    public function holdersOf(NotificationEntry $entry): array
    {
        if ($entry->startingRoleKeys === []) {
            return [];
        }
        $roleKeys = $this->holdings->inUse()->whereIn('starting_key', $entry->startingRoleKeys)->pluck('id')->all();
        if ($roleKeys === []) {
            return [];
        }
        $personKeys = array_values(array_map('intval', $this->holdings->current()->whereIn('role_id', $roleKeys)->pluck('person_id')->all()));

        return $this->counting($personKeys);
    }

    /**
     * Everyone who holds the global admin permission through a role now, each once, in the order they were
     * recorded: whom a notice to a role turns to when its roles reach nobody else (R211).
     *
     * @return list<Person>
     */
    public function systemAdmins(): array
    {
        return $this->counting(array_map(static fn (PermissionHolding $holding): int => $holding->person->id, $this->holdings->holders(Permission::SystemGlobalAdmin)));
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
