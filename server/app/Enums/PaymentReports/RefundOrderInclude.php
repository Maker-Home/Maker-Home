<?php

declare(strict_types=1);

namespace App\Enums\PaymentReports;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of an order to give money back (API-25, PAY-10): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum RefundOrderInclude: string implements RecordIncludeName
{
    /** What it gives back of each line the payment paid, in the order the lines were named, 50 to a page, as listRefundOrderLines lists them. */
    case Lines = 'lines';

    /**
     * The read of an order to give money back.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readRefundOrder';
    }
}
