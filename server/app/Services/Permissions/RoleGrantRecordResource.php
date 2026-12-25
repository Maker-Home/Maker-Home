<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PathRecordResource;
use App\Http\Resources\Roles\RoleGrant as RoleGrantResource;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;

/**
 * A person's holding of a role as the person's read and the list of holdings give it, built again under the lock
 * every change of a role or a holding takes ({@see RoleService::lock()}), for the check of a write's `If-Match`
 * (API-26, PRM-5): the holding the path names, of the person the path names, while it counts. The answer writer
 * cuts it to what the caller is given, as it does each of those answers. A holding ended or moved meanwhile is no
 * record to answer.
 */
final readonly class RoleGrantRecordResource implements PathRecordResource
{
    /** The path parameter that names a holding. */
    public const string PARAMETER = 'roleGrantId';

    /**
     * @param  RoleService  $roles  The lock every change of a role takes.
     * @param  RoleGrantReader  $roleGrants  The holdings that count now.
     * @param  RoleGrantService  $grants  Builds a holding as its answers give it.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantReader $roleGrants,
        private RoleGrantService $grants,
        private PersonMentions $mentions,
    ) {}

    /**
     * Take the roles' lock, and answer the holding the path names as the person's read gives it.
     *
     * @param  ResolvedPath  $path  The path's records, the person and the holding among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RoleGrantResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        $person = $path->records['personId'] ?? null;
        if (! $named instanceof RoleGrant || ! $person instanceof Person) {
            return null;
        }
        $this->roles->lock();
        $stored = $this->roleGrants->inDate()->whereKey($named->id)->where('person_id', $person->id)->first();

        return $stored === null ? null : RoleGrantResource::of($this->grants->views([$stored])[0], $this->mentions->givenTo($caller));
    }
}
