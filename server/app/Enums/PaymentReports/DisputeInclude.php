<?php

declare(strict_types=1);

namespace App\Enums\PaymentReports;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a dispute (API-25, PAY-11): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum DisputeInclude: string implements RecordIncludeName
{
    /** The notes admins wrote on it, the oldest first, ten to a page, as listDisputeNotes lists them. Given to a caller who sees the payer's admin class. */
    case Notes = 'notes';

    /**
     * The read of a dispute.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readDispute';
    }
}
