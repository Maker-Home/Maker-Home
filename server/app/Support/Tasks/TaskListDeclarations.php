<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;

/**
 * The task lists the parts have declared (docs/design.md QUE-1, QUE-3): each part that owns a task list's fact
 * declares it here from its own service provider's `boot()`, so no list of task lists is kept in one file.
 *
 *     $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::GoneQuiet, ...));
 *
 * A key is declared once; a task list of the catalogue that no part declares has no tasks and is not
 * listed. A part whose records also belong in a task list another part declares adds its reader to it, before
 * or after the declaration, whichever part boots first:
 *
 *     $this->app->make(TaskListDeclarations::class)->addReader(TaskListKey::PaymentsWithNoMember, ...);
 */
final class TaskListDeclarations
{
    /** @var array<string, TaskListDeclaration> By the task list's key. */
    private array $declared = [];

    /** @var array<string, list<\Closure(): TaskListReader>> The readers added to a task list not declared yet, by its key. */
    private array $added = [];

    /**
     * Declare a task list.
     *
     * @param  TaskListDeclaration  $declaration  The task list.
     *
     * @throws \LogicException When its key is declared already.
     */
    public function declare(TaskListDeclaration $declaration): void
    {
        if (isset($this->declared[$declaration->key->value])) {
            throw new \LogicException("The task list {$declaration->key->value} is declared twice.");
        }
        foreach ($this->added[$declaration->key->value] ?? [] as $reader) {
            $declaration = $declaration->joinedWith($reader);
        }
        unset($this->added[$declaration->key->value]);
        $this->declared[$declaration->key->value] = $declaration;
    }

    /**
     * Add a second reader to a task list another part declares, so the task list's tasks are both readers'.
     *
     * @param  TaskListKey  $key  The task list.
     * @param  \Closure(): TaskListReader  $reader  Makes the reader.
     */
    public function addReader(TaskListKey $key, \Closure $reader): void
    {
        if (isset($this->declared[$key->value])) {
            $this->declared[$key->value] = $this->declared[$key->value]->joinedWith($reader);

            return;
        }
        $this->added[$key->value][] = $reader;
    }

    /**
     * A declared task list by its key; null when no part declared it.
     *
     * @param  TaskListKey  $key  The key.
     */
    public function find(TaskListKey $key): ?TaskListDeclaration
    {
        return $this->declared[$key->value] ?? null;
    }

    /**
     * Every declared task list, in the catalogue's order.
     *
     * @return list<TaskListDeclaration>
     */
    public function all(): array
    {
        $all = [];
        foreach (TaskListKey::cases() as $key) {
            if (isset($this->declared[$key->value])) {
                $all[] = $this->declared[$key->value];
            }
        }

        return $all;
    }
}
