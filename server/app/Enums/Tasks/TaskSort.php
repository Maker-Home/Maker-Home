<?php

declare(strict_types=1);

namespace App\Enums\Tasks;

/**
 * The orders a task list's tasks can be asked for in (docs/design.md QUE-2, API-5): by since when each task's
 * fact has held, a leading minus from last to first. Tasks alike in the order come by their id, in the same
 * direction, so the order is total.
 */
enum TaskSort: string
{
    /** Since when, the oldest first. */
    case Since = 'since';

    /** Since when, the newest first. */
    case SinceDescending = '-since';
}
