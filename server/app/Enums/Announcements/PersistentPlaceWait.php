<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * What an announcement waits for at a persistent place, while it is not shown there (docs/design.md MSG-12).
 */
enum PersistentPlaceWait: string
{
    /** Its start. */
    case Start = 'start';

    /** Room: the text the place held before and the announcements that started earlier fill it. */
    case Room = 'room';

    /** Its messaging plugin: it is off, does not fit, or cannot keep an announcement in a place. */
    case Plugin = 'plugin';

    /** The next run of the job that keeps the places, which puts it up. */
    case NextRun = 'nextRun';
}
