<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of a case's read (API-25, PAY-26): what a caller may ask for by name in
 * `include`, answered beside the case under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's
 * `nextCursor`.
 */
enum RecoveryCaseInclude: string implements RecordIncludeName
{
    /** The messages sent about the case, newest first, 25 to a page, as listRecoveryCaseMessages lists them. */
    case Messages = 'messages';

    /** The notes admins wrote on the case, newest first, 25 to a page, as listRecoveryCaseNotes lists them. */
    case Notes = 'notes';

    /** The invoice lines it is open for, with what each still owes, in the order they were added, 25 to a page, as listRecoveryCaseLines lists them. */
    case Lines = 'lines';

    /** The charge that failed and every charge since that pays its lines, the oldest first, 25 to a page, as listRecoveryCaseCharges lists them. */
    case Charges = 'charges';

    /**
     * The case's read.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readRecoveryCase';
    }
}
