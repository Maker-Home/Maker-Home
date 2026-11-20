<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * What the hourly write of the import source's roll did for one person (docs/design.md MIG-42).
 */
enum SourceRollWriteOutcome: string
{
    /** The source's record was written, or found already as it should be. */
    case Written = 'written';

    /** Writing is off: this is what would have been written, and nothing was sent. */
    case WouldWrite = 'wouldWrite';

    /** The source refused the write; it is the plugin's fault, and the person's record is to be settled by hand. */
    case Refused = 'refused';

    /** Nothing was written, and the person is left for the membership role; the detail says why. */
    case Left = 'left';
}
