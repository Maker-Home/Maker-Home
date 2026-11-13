<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Services\Permissions\GivenRolePathResolver;
use App\Services\Permissions\HoldingsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\PermissionKeyPathResolver;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RolePathResolver;
use App\Services\Permissions\RoleService;
use App\Services\Permissions\RolesReferenceHolder;
use App\Services\Permissions\RoleUses;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\LiveRolePowers;
use App\Support\Permissions\NoKeyPermissions;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The permissions part (docs/design.md section 13.3, PRM-1 to PRM-11, PRM-14, PRM-15): the one permission
 * function, the roles and who holds them, and the starting roles, which a migration makes at install.
 *
 * The permission function is bound for the whole server, and Laravel's gate is pointed at it: every
 * `can`, `authorize` and `@can` is answered by it, with a permission key as the ability and the record
 * as the first argument, and it always answers, so no policy and no gate definition is ever reached. The
 * gate asks no guard for a user: the caller is the one the API layer identified on the request.
 * What a key alone was given is the integration keys part's to bind, and whether a role's powers are
 * live is the second factor part's (SEC-21); until they bind their own, a key holds nothing and a role's
 * powers are always live. The part resolves the path parameters `roleId`, `givenRoleId` and
 * `permissionKey`, and moves its references to a person in a merge.
 */
final class PermissionsServiceProvider extends ServiceProvider
{
    /**
     * Bind the permission function, the part's services and the stand-ins for the two seams.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(HoldingsMemo::class);
        $this->app->singleton(RoleUses::class);
        $this->app->singleton(RoleHoldings::class);
        $this->app->singleton(RoleService::class);
        $this->app->singleton(RoleGrantService::class);
        $this->app->singleton(SystemAdmins::class, RoleGrantService::class);
        $this->app->singleton(PermissionFunction::class);
        $this->app->singleton(PermissionAnswer::class, PermissionFunction::class);
        $this->app->singletonIf(KeyPermissions::class, NoKeyPermissions::class);
        $this->app->singletonIf(RolePowers::class, LiveRolePowers::class);
        // The gate answers from the caller the API layer identified, never from Laravel's signed-in user.
        $this->app->extend(GateContract::class, static fn (GateContract $gate): GateContract => $gate->forUser(null));
    }

    /**
     * Point the gate at the permission function, resolve the part's path parameters, and register the
     * part's holder of references to people.
     */
    public function boot(): void
    {
        Gate::before(function (mixed $user, string $ability, array $arguments = []): bool {
            $permission = Permission::tryFrom($ability);
            if ($permission === null) {
                return false;
            }
            try {
                $caller = Caller::of($this->app->make(Request::class));
            } catch (\LogicException) {
                $caller = Caller::nobody();
            }
            $answers = $this->app->make(PermissionAnswer::class);
            $record = $arguments[0] ?? null;

            return is_object($record) ? $answers->forRecord($caller, $permission, $record) : $answers->forOperation($caller, $permission) === true;
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('roleId', fn (): PathRecordResolver => $this->app->make(RolePathResolver::class));
        $paths->register('givenRoleId', fn (): PathRecordResolver => $this->app->make(GivenRolePathResolver::class));
        $paths->register('permissionKey', fn (): PathRecordResolver => $this->app->make(PermissionKeyPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('permissionKey', 'A permission key from the catalogue.', enum: Permission::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RolesReferenceHolder::class));
    }
}
