<?php

declare(strict_types=1);

namespace App\Enums\Queues;

/**
 * Whether a queue posts to an admin channel, and what (docs/design.md QUE-4, SLK-6): the contract's
 * `queuePosting.mode`.
 */
enum PostingMode: string
{
    /** It posts nothing. */
    case None = 'none';

    /** It posts a summary once a day. */
    case DailySummary = 'dailySummary';

    /** It posts each new item. */
    case EachItem = 'eachItem';
}
