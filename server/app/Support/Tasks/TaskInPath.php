<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Contracts\Permissions\PersonDisclosure;
use App\Contracts\Permissions\RoleAuthorizedRecord;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;

/**
 * One task of a task list as a path names it (docs/design.md QUE-2): the task list and the task's detail as it
 * holds now. A task is reached through the roles its task list is given to, as its task list is, and a task
 * about a person only by a caller who may see all its task list tells of that person (R106), so a task the
 * caller is not given is not found before its input is read.
 */
final readonly class TaskInPath implements PersonDisclosure, RoleAuthorizedRecord
{
    /**
     * @param  TaskListInPath  $taskList  The task list it is in.
     * @param  TaskDetails  $detail  Why it is there.
     */
    public function __construct(
        public TaskListInPath $taskList,
        public TaskDetails $detail,
    ) {}

    /**
     * The row keys of the roles its task list is given to.
     *
     * @return list<int>
     */
    #[\Override]
    public function roleKeys(): array
    {
        return $this->taskList->roleKeys;
    }

    /**
     * The person the task is about.
     */
    #[\Override]
    public function subjectId(): ?PublicId
    {
        return $this->detail->person?->publicId();
    }

    /**
     * What its task list tells of that person.
     *
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function disclosures(): array
    {
        return $this->taskList->declaration->key->tells();
    }
}
