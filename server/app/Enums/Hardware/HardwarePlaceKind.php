<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * What kind of thing a piece of hardware is placed at (docs/design.md D38).
 */
enum HardwarePlaceKind: string
{
    /** A tool people use, such as a laser cutter. */
    case Tool = 'tool';

    /** A room, a door or a zone. */
    case Area = 'area';

    /** An event, for its time. */
    case Event = 'event';
}
