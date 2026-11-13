<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * Whether an operation asks for a fresh proof (docs/design.md SEC-59, API-10): the catalogue
 * `x-catalogues.freshProof`.
 */
enum FreshProof: string
{
    /** No proof is asked. */
    case None = 'none';

    /**
     * A proof each time, tied to the operation and the record. It counts for that one call and no other.
     */
    case Each = 'each';

    /** A proof given in the last few minutes is enough. How many minutes is a setting. */
    case Recent = 'recent';
}
