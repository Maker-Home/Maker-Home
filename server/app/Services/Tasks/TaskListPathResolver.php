<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\PathRecordResolver;
use App\Enums\Catalogue\TaskListKey;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListInPath;

/**
 * Resolves `taskListKey` in a path (docs/design.md QUE-1, SEC-10): a declared task list, with what is set on
 * it. A key that is not in the catalogue, or that no part declared, is not found. Whether the caller
 * may reach the task list is the permission function's, asked next: a task list given to none of the caller's
 * roles is answered as not found too.
 */
final readonly class TaskListPathResolver implements PathRecordResolver
{
    /**
     * @param  TaskListDeclarations  $declarations  The declared task lists.
     * @param  TaskListSettings  $settings  What is set on each.
     */
    public function __construct(
        private TaskListDeclarations $declarations,
        private TaskListSettings $settings,
    ) {}

    /**
     * The task list a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?TaskListInPath
    {
        $key = TaskListKey::tryFrom($value);
        $declaration = $key === null ? null : $this->declarations->find($key);

        return $declaration === null ? null : $this->settings->of($declaration);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
