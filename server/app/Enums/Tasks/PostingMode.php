<?php

declare(strict_types=1);

namespace App\Enums\Tasks;

/**
 * Whether a task list posts to an admin channel, and what (docs/design.md QUE-4, SLK-6).
 */
enum PostingMode: string
{
    /** It posts nothing. */
    case None = 'none';

    /** It posts a summary once a day. */
    case DailySummary = 'dailySummary';

    /** It posts each new task to the places set on it. */
    case EachItem = 'eachItem';

    /**
     * It posts each new task to the alert place the system settings name, and to no place set on it:
     * the security events task list's starting mode, so a host installed as written hears of them (SEC-28).
     */
    case AlertDestination = 'alertDestination';
}
