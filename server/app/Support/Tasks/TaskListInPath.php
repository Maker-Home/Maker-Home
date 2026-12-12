<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Contracts\Permissions\RoleAuthorizedRecord;
use App\Models\Tasks\TaskList;
use App\Support\PublicId;

/**
 * One task list as a path names it and an answer gives it (docs/design.md QUE-1, QUE-3, D155): its
 * declaration, its record where one was made, the roles it is given to, and where it posts.
 *
 * It is a record reached through the roles it is given to, so the permission function answers
 * `taskListRole` for a caller who holds one of them, and a task list given to none of the caller's roles is
 * answered as not found.
 */
final readonly class TaskListInPath implements RoleAuthorizedRecord
{
    /**
     * @param  TaskListDeclaration  $declaration  The task list.
     * @param  ?TaskList  $record  What was set on it; null before anything was.
     * @param  list<int>  $roleKeys  The row keys of the roles in use it is given to.
     * @param  list<PublicId>  $roleIds  The same roles' ids, in the same order.
     * @param  TaskListPosting  $posting  Where it posts.
     */
    public function __construct(
        public TaskListDeclaration $declaration,
        public ?TaskList $record,
        public array $roleKeys,
        public array $roleIds,
        public TaskListPosting $posting,
    ) {}

    /**
     * The row keys of the roles it is given to.
     *
     * @return list<int>
     */
    #[\Override]
    public function roleKeys(): array
    {
        return $this->roleKeys;
    }
}
