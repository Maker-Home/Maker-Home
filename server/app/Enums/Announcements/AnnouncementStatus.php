<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * Where an announcement stands (docs/design.md MSG-12): worked out from whether it was retired, and never
 * kept.
 */
enum AnnouncementStatus: string
{
    /** Shown on the homes, and on the website where it is ticked. */
    case Current = 'current';

    /** Off the homes, kept on record with what was sent. */
    case Retired = 'retired';
}
