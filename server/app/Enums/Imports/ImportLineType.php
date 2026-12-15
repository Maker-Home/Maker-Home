<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * The type of source record a line of what a run could not place is about (docs/design.md MIG-3), as the
 * line names it.
 */
enum ImportLineType: string
{
    /** A person's record. */
    case People = 'people';

    /** A household, which the source calls a bundle or a group. */
    case Households = 'households';

    /** A membership's record. */
    case Memberships = 'memberships';

    /** A session's record. */
    case Events = 'events';
}
