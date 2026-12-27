<?php

declare(strict_types=1);

namespace App\Enums\Imports;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of an import run (API-25, MIG-3): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum ImportRunInclude: string implements RecordIncludeName
{
    /** Its comparison with its source, counts and totals on both sides, in its order, fifty to a page, as listImportRunComparisonRows lists them. Empty until the run finishes. */
    case Comparison = 'comparison';

    /**
     * The read of an import run.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readImportRun';
    }
}
