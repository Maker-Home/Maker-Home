<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * Where a piece of hardware stands (docs/design.md D38, R586), worked out from its record and its keys
 * whenever it is asked, and never stored.
 */
enum HardwareState: string
{
    /** It has never been set up: no key was ever made for it. A set-up code may be waiting. */
    case NotSetUp = 'notSetUp';

    /** Its key works. */
    case Working = 'working';

    /** It was set up and its key was cut off. Setting it up again brings it back. */
    case CutOff = 'cutOff';

    /** It is gone, and is kept on record only. Nothing is done with it any more. */
    case Retired = 'retired';
}
