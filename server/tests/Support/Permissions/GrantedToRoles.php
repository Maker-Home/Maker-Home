<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\RoleAuthorizedRecord;

/**
 * A record given to some roles, as a queue is: the shape the permission function reads.
 */
final readonly class GrantedToRoles implements RoleAuthorizedRecord
{
    /**
     * @param  list<int>  $roleKeys  The roles' row keys.
     */
    public function __construct(private array $roleKeys) {}

    /**
     * The roles it is given to.
     *
     * @return list<int>
     */
    #[\Override]
    public function roleKeys(): array
    {
        return $this->roleKeys;
    }
}
