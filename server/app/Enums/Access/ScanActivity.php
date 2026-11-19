<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What a line of the type `scan` in a person's activity says happened (docs/design.md ADM-2, ACC-13): the
 * answer the server gave to one check of their credential at a door or a machine.
 */
enum ScanActivity: string
{
    /** The check allowed: the person was let in, or the machine started. */
    case Allowed = 'allowed';

    /** The check refused, with the reason a reader shows. */
    case Refused = 'refused';
}
