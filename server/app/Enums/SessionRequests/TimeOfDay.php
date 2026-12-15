<?php

declare(strict_types=1);

namespace App\Enums\SessionRequests;

/**
 * A time of day that suits a person for a session (docs/design.md EVT-17), in the order of the day.
 */
enum TimeOfDay: string
{
    /** The morning. */
    case Morning = 'morning';

    /** The afternoon. */
    case Afternoon = 'afternoon';

    /** The evening. */
    case Evening = 'evening';
}
