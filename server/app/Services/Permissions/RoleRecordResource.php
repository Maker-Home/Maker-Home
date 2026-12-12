<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Roles\ReadRole;
use App\Http\Resources\Roles\Role as RoleResource;
use App\Models\Permissions\Role;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A role as its read gives it to the caller, built again under the lock every change of a role or a holding
 * takes ({@see RoleService::lock()}), for the check of a write's `If-Match` (docs/design.md API-26, PRM-4):
 * what {@see ReadRole} answers, and nothing to a caller without the permission the read declares
 * ({@see ReadPermission}), who so drew no version. A role retired meanwhile is no record to answer.
 */
final readonly class RoleRecordResource implements PathRecordResource
{
    /** The path parameter that names a role. */
    public const string PARAMETER = 'roleId';

    /**
     * @param  RoleService  $roles  The lock every change of a role takes.
     * @param  RoleGrantReader  $grants  The roles in use, and the permissions each carries apart.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     * @param  RoleNeeds  $needs  The certifications each needs.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantReader $grants,
        private ReadPermission $reads,
        private RoleNeeds $needs,
    ) {}

    /**
     * Take the roles' lock, and answer the role the path names as its read would; nothing where the read would
     * refuse the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the role among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RoleResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Role || ! $this->reads->isGrantedFor($caller, ReadRole::class, $named)) {
            return null;
        }
        $this->roles->lock();
        $role = $this->grants->inUse()->whereKey($named->id)->first();

        return $role === null ? null : RoleResource::of($role, $this->grants->listPermissionsByRole([$role])[$role->id] ?? [], $this->needs->of([$role])[$role->id] ?? []);
    }
}
