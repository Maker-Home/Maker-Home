<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * Whether an operation asks for a reauthentication (docs/design.md SEC-59, API-10): the catalogue
 * `x-catalogues.reauthentication`.
 */
enum Reauthentication: string
{
    /** No reauthentication is asked. */
    case None = 'none';

    /**
     * A reauthentication each time, tied to the operation and the record. It counts for that one call and no other.
     */
    case Each = 'each';

    /** A reauthentication given in the last few minutes is enough. How many minutes is a setting. */
    case Recent = 'recent';
}
