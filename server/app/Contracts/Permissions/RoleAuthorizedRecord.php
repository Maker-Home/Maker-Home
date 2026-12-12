<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record reached through the roles it is given to (docs/design.md QUE-1, D155): a task list. Which roles
 * those are is data on the record, kept by the part that owns it; the permission function answers the
 * relationship `taskListRole` for a caller who holds one of them, with its powers live.
 */
interface RoleAuthorizedRecord
{
    /**
     * The row keys of the roles the record is given to.
     *
     * @return list<int>
     */
    public function roleKeys(): array;
}
