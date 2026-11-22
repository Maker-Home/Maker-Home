<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * Where an announcement stands (docs/design.md MSG-12): worked out from its start, its end, whether it was
 * retired and the time now, and never kept.
 */
enum AnnouncementStatus: string
{
    /** Its start is to come: shown nowhere yet. */
    case Scheduled = 'scheduled';

    /** Between its start and its end: shown on the homes, and on the visitors' home where it is shown to everyone. */
    case Current = 'current';

    /** Past its end, or retired: shown nowhere, kept on record with what was sent. */
    case Ended = 'ended';
}
