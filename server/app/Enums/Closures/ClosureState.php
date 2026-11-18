<?php

declare(strict_types=1);

namespace App\Enums\Closures;

/**
 * Where a closure stands (docs/design.md EVT-27, P6), worked out each time and never kept: lifted once it
 * is lifted; otherwise ended once its period has passed; otherwise declared.
 */
enum ClosureState: string
{
    /** Declared, and neither lifted nor past its period. */
    case Declared = 'declared';

    /** Its period has passed, and it was not lifted. */
    case Ended = 'ended';

    /** Lifted, and the reopening announced. */
    case Lifted = 'lifted';
}
