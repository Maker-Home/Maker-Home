<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * What type of thing a piece of hardware is located at (docs/design.md D38, HW-11).
 */
enum HardwareLocationType: string
{
    /** A tool people use, such as a laser cutter. */
    case Tool = 'tool';

    /** A room, a door or a zone. */
    case Area = 'area';
}
