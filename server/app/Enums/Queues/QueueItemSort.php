<?php

declare(strict_types=1);

namespace App\Enums\Queues;

/**
 * The orders a queue's items can be asked for in (docs/design.md QUE-2, API-5): by since when each item's
 * fact has held, a leading minus from last to first. Items alike in the order come by their id, in the same
 * direction, so the order is total.
 */
enum QueueItemSort: string
{
    /** Since when, the oldest first. */
    case Since = 'since';

    /** Since when, the newest first. */
    case SinceDescending = '-since';
}
