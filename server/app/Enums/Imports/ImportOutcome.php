<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What an import did with one record from its source (MIG-3): made a local record,
 * changed one, found one already as the source has it, could not place it, or was refused by a rule
 * here, such as a record this system is in charge of (MIG-25).
 */
enum ImportOutcome: string
{
    /** A local record was made from it. */
    case Made = 'made';

    /** Its local record was changed to match it. */
    case Changed = 'changed';

    /** Its local record was found already as the source has it. */
    case Unchanged = 'unchanged';

    /** It could not be placed, and a line says why. */
    case Unplaced = 'unplaced';

    /** A rule here refused it, such as a record this system is in charge of (MIG-25). */
    case Refused = 'refused';
}
