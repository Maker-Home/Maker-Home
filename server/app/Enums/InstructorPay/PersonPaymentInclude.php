<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a person payment (API-25, INS-6): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum PersonPaymentInclude: string implements RecordIncludeName
{
    /** The approved lines of earnings it covers in full, the oldest first, fifty to a page, as listPersonPaymentEarnings lists them. */
    case Earnings = 'earnings';

    /**
     * The read of a person payment.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readPersonPayment';
    }
}
