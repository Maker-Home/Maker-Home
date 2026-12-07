<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Contracts\Tasks\TaskListSummary;
use App\Enums\Catalogue\TaskListKey;
use App\Support\Permissions\StartingRoles;

/**
 * One task list as the part that owns its fact declares it (docs/design.md QUE-1, QUE-3, D155): its key
 * from the catalogue, its name as people read it, the names of the roles it is given to when the system
 * starts, and its reader, made only when its tasks are asked for. It may name its own daily summary,
 * posted in place of the plain line of its name and count (QUE-4); one that names none posts that line.
 * A task list whose tasks have no fact that changes afterwards is declared resolvable (QUE-2): a person resolves
 * its tasks, and each is a count of repeats of one fault.
 */
final readonly class TaskListDeclaration
{
    /**
     * @param  TaskListKey  $key  Its key.
     * @param  string  $name  Its name, plain words with nothing of the organization.
     * @param  list<string>  $startingRoles  The starting roles it is given to (QUE-3), each by the name the table of
     *                                       starting roles gives it, which finds the role by its key whatever it is
     *                                       called now ({@see StartingRoles}).
     * @param  \Closure(): TaskListReader  $reader  Makes its reader.
     * @param  (\Closure(): TaskListSummary)|null  $summary  Makes its own daily summary; null for the plain line.
     * @param  bool  $resolvable  Whether its tasks have no fact that changes, so a person resolves them and each counts repeats.
     *
     * @throws \InvalidArgumentException When the name is empty.
     */
    public function __construct(
        public TaskListKey $key,
        public string $name,
        public array $startingRoles,
        public \Closure $reader,
        public ?\Closure $summary = null,
        public bool $resolvable = false,
    ) {
        if (trim($name) === '') {
            throw new \InvalidArgumentException("The task list {$key->value} has a name.");
        }
    }

    /**
     * Its reader.
     */
    public function reader(): TaskListReader
    {
        return ($this->reader)();
    }

    /**
     * Its own daily summary; null where it posts the plain line.
     */
    public function summary(): ?TaskListSummary
    {
        return $this->summary === null ? null : ($this->summary)();
    }

    /**
     * The same task list, with a second reader that another part gives its tasks by: its reader then reads
     * the tasks of both ({@see JoinedTaskListReader}). Its summary stays its own.
     *
     * @param  \Closure(): TaskListReader  $reader  Makes the second reader.
     */
    public function joinedWith(\Closure $reader): self
    {
        $first = $this->reader;

        return new self($this->key, $this->name, $this->startingRoles, static fn (): TaskListReader => new JoinedTaskListReader([$first(), $reader()]), $this->summary, $this->resolvable);
    }
}
