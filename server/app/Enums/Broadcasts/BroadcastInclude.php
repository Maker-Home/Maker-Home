<?php

declare(strict_types=1);

namespace App\Enums\Broadcasts;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a broadcast (API-25, MSG-4): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum BroadcastInclude: string implements RecordIncludeName
{
    /** The mailing lists it goes to, in the order they were chosen, fifty to a page, as listBroadcastMailingLists lists them. */
    case MailingLists = 'mailingLists';

    /**
     * The read of a broadcast.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readBroadcast';
    }
}
