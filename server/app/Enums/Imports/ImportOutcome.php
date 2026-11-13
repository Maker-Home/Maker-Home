<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What an import did with one record from its source (docs/design.md MIG-3): made a local record,
 * changed one, found one already as the source has it, could not place it, or was refused by a rule
 * here, such as a record this system is in charge of (MIG-25).
 */
enum ImportOutcome: string
{
    case Made = 'made';
    case Changed = 'changed';
    case Unchanged = 'unchanged';
    case Unplaced = 'unplaced';
    case Refused = 'refused';
}
