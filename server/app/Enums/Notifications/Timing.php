<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * When a notification goes (docs/design.md NTF-1, NTF-7).
 */
enum Timing: string
{
    /** At once. */
    case AtOnce = 'atOnce';

    /** At a decent hour. */
    case DecentHour = 'decentHour';

    /** In one summary a day. */
    case DailySummary = 'dailySummary';
}
