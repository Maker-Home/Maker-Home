<?php

declare(strict_types=1);

namespace App\Enums\Items;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of an extra item (docs/design.md API-25, R577, SVC-10, SVC-12): what a caller may ask
 * for by name in `include`, answered beside the item under `included`. Each is the first page of a list of the
 * item's that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum ItemInclude: string implements RecordIncludeName
{
    /** The item's numbered units, retired ones included, the oldest first, fifty to a page, as listItemUnits lists them. */
    case Units = 'units';

    /** The entries on the item's waitlist, in line order, every state, two hundred to a page, as listItemWaitlistEntries lists them. */
    case WaitlistEntries = 'waitlistEntries';

    /**
     * The read of an extra item.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readItem';
    }
}
