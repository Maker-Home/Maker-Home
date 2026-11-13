<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\Suspensions;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Support\Notifications\NotificationEntry;
use App\Support\PublicId;

/**
 * The roles a notification to a role tells, and who holds them (docs/design.md NTF-1, NTF-5, P13): the
 * roles still in use that carry the names the entry gives, as a queue names its starting roles, and
 * everyone whose holding of one of them counts now. A suspended holder is told nothing, since a role
 * gives a suspended person nothing, and nor is a record merged into another. Admin notices go to roles
 * and never to one named person.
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
        if ($entry->roleNames === []) {
            return [];
        }

        return array_values(array_map(
            static fn (Role $role): PublicId => $role->publicId(),
            $this->holdings->inUse()->whereIn('name', $entry->roleNames)->orderBy('id')->get()->all(),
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
        if ($entry->roleNames === []) {
            return [];
        }
        $roleKeys = $this->holdings->inUse()->whereIn('name', $entry->roleNames)->pluck('id')->all();
        $personKeys = array_values(array_unique(array_map('intval', $this->holdings->current()->whereIn('role_id', $roleKeys)->pluck('person_id')->all())));
        $holders = Person::query()->whereIn('id', $personKeys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all();

        return array_values(array_filter($holders, fn (Person $person): bool => ! $this->suspensions->isSuspended($person)));
    }
}
