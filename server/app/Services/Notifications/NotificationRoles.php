<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\Suspensions;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Support\Notifications\NotificationEntry;
use App\Support\PublicId;
use Psr\Log\LoggerInterface;

/**
 * The roles a notification to a role tells, and who holds them (docs/design.md NTF-1, NTF-5, P13, R108):
 * the roles still in use made as the starting roles the entry names, found by their starting key, which
 * a rename does not change, and everyone whose holding of one of them counts now. A suspended holder is
 * told nothing, since a role gives a suspended person nothing, and nor is a record merged into another.
 * Admin notices go to roles and never to one named person. A notice that finds no role in use, or no
 * holder who counts, is logged as an error, since then nobody is told what it watches for.
 */
final readonly class NotificationRoles
{
    /**
     * @param  RoleHoldings  $holdings  The roles in use and the holdings that count.
     * @param  Suspensions  $suspensions  Who is suspended.
     * @param  LoggerInterface  $log  Says when a notice tells nobody.
     */
    public function __construct(
        private RoleHoldings $holdings,
        private Suspensions $suspensions,
        private LoggerInterface $log,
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
        $context = ['notificationKey' => $entry->key, 'startingRoleKeys' => implode(',', $entry->startingRoleKeys)];
        $roleKeys = $this->holdings->inUse()->whereIn('starting_key', $entry->startingRoleKeys)->pluck('id')->all();
        if ($roleKeys === []) {
            $this->log->error('A notice to a role finds no role in use', $context);

            return [];
        }
        $personKeys = array_values(array_unique(array_map('intval', $this->holdings->current()->whereIn('role_id', $roleKeys)->pluck('person_id')->all())));
        $holders = Person::query()->whereIn('id', $personKeys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all();
        $counting = array_values(array_filter($holders, fn (Person $person): bool => ! $this->suspensions->isSuspended($person)));
        if ($counting === []) {
            $this->log->error('A notice to a role finds nobody who holds it', $context);
        }

        return $counting;
    }
}
