<?php

declare(strict_types=1);

namespace App\Enums\Pricing;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a discount code (API-25, PAY-17): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum DiscountCodeInclude: string implements RecordIncludeName
{
    /** Its claims not released, the newest first, ten to a page, each with the order that holds it and whether it counts as a use: the first page of listDiscountCodeClaims kept to those not released. */
    case Claims = 'claims';

    /**
     * The read of a discount code.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readDiscountCode';
    }
}
