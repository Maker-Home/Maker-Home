<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * Where a person stands in the liability waiver at a moment, as the access decision reads it (docs/design.md
 * AGR-3, AGR-4, AGR-8, ACC-2 step 5).
 */
enum WaiverStatus: string
{
    /** The person is current in the waiver, with every signature it asks of them. */
    case Current = 'current';

    /** The person is not current in the waiver: never signed, a signature run out, or a part still to sign. */
    case NotCurrent = 'notCurrent';

    /** No agreement is named as the waiver, so nobody can be current in it. */
    case NotSetUp = 'notSetUp';
}
