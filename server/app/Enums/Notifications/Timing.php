<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * When a notification goes (docs/design.md NTF-1, NTF-7).
 */
enum Timing: string
{
    case AtOnce = 'atOnce';
    case DecentHour = 'decentHour';
    case DailySummary = 'dailySummary';
}
