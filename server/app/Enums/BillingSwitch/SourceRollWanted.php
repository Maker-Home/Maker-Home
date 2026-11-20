<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * What the import source should show of a membership this system bills, while the source's roll is still
 * read (docs/design.md MIG-42, MIG-26): in force there, not in force there, or added there, for a person
 * who has no record there yet.
 */
enum SourceRollWanted: string
{
    /** In force there, at no charge: it stands good or in grace here and its person is not suspended. */
    case InForce = 'inForce';

    /** Not in force there: it lapsed or ended here, or its person is suspended. */
    case NotInForce = 'notInForce';

    /** Added there, unbilled: it should be in force and its person has no record there. */
    case Added = 'added';
}
