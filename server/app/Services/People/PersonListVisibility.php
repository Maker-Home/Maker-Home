<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whether a caller may read a list of people as asked (docs/design.md ADM-1, API-5, SEC-10): the one
 * answer for the list itself and for a person's place in it. A list names no one record, so it is read
 * only by a caller who holds the permission to view people, and it is filtered and sorted only on fields whose
 * visibility class the caller may see for everyone, as the permission function says, and on what no
 * class shows only with the permission that filter asks for everyone. A refusal names the
 * permission that would show its field, and is counted as a security event, as a refusal for a missing
 * permission always is (SEC-28), once the operation's transaction has ended, so the count stands although
 * the operation answers a refusal.
 */
final readonly class PersonListVisibility
{
    /**
     * @param  Authorizer  $permissions  Which fields the caller may see for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * Whether the caller may read the list, filtered and ordered on fields of these classes, and filtered
     * on what these permissions show.
     *
     * @param  Caller  $caller  The caller.
     * @param  list<VisibilityClass>  $asked  The class of each field the call filters or sorts on.
     * @param  list<Permission>  $permissions  The permission each other filter asks for everyone.
     * @return true|Refusal A refusal with code `permissionMissing` naming the permission that would show
     *                      a field, or `secondFactorNeeded` where only the caller's roles would show it
     *                      and those powers are not live.
     */
    public function mayRead(Caller $caller, array $asked, array $permissions = []): true|Refusal
    {
        $needed = [Permission::MembersPersonView, ...array_map(static fn (VisibilityClass $class): Permission => $class->getVisibilityPermission(), $asked), ...$permissions];
        foreach ($needed as $permission) {
            $everyone = $this->permissions->checkAllRecords($caller, $permission);
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->countPermissionRefusal($caller->logName());
                });

                return $everyone;
            }
        }

        return true;
    }

    /**
     * Whether words searched for may be found in the legal name and the address messages go to, which the
     * caller may search only where they may see them for everyone (MEM-13).
     *
     * @param  Caller  $caller  The caller.
     */
    public function searchesProfile(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, VisibilityClass::Profile->getVisibilityPermission()) === true;
    }
}
