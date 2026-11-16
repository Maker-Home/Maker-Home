<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * What type of event it is, worked out from whether it names a course (docs/design.md EVT-1).
 */
enum EventType: string
{
    /** A class: it teaches a course. */
    case ClassOfCourse = 'class';

    /** A general event: it names no course. */
    case GeneralEvent = 'generalEvent';
}
