<?php

declare(strict_types=1);

namespace App\Enums\Payments;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a charge (API-25, PAY-16): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum ChargeInclude: string implements RecordIncludeName
{
    /** What it pays of each invoice line, in order, 50 to a page, as listChargeLines lists them. */
    case Lines = 'lines';

    /**
     * The read of a charge.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readCharge';
    }
}
