<?php

declare(strict_types=1);

namespace App\Enums\Recovery;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of a case's read (docs/design.md API-25, R577, PAY-26): what a caller may ask for by name in
 * `include`, answered beside the case under `included`. Each is the first page of a list that has an
 * operation of its own, which goes on from the page's `nextCursor`.
 */
enum RecoveryCaseInclude: string implements RecordIncludeName
{
    /** The messages sent about the case, newest first, 25 to a page, as listRecoveryCaseMessages lists them. */
    case Messages = 'messages';

    /** The notes admins wrote on the case, newest first, 25 to a page, as listRecoveryCaseNotes lists them. */
    case Notes = 'notes';

    /**
     * The case's read.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readRecoveryCase';
    }
}
