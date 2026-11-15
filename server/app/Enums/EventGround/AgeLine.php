<?php

declare(strict_types=1);

namespace App\Enums\EventGround;

/**
 * What a course or an event allows a person of one age band (docs/design.md AGE-4): one line for each
 * band, named by the age the band starts at. A band with no line reads alone.
 */
enum AgeLine: string
{
    /** A person of the band can attend by themselves (AGE-4). */
    case Alone = 'alone';

    /** A person of the band can attend only with their guardian attending too (AGE-4, AGE-6). */
    case WithGuardian = 'withGuardian';

    /** A person of the band cannot register (AGE-4). */
    case NotAtAll = 'notAtAll';
}
