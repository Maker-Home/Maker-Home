<?php

declare(strict_types=1);

namespace App\Support\Hardware;

/**
 * The bounds of a piece of hardware's fields (docs/design.md D38), held by its input and by its table.
 */
final readonly class HardwareFields
{
    /** The most characters a name has. */
    public const int NAME_LENGTH = 100;
}
