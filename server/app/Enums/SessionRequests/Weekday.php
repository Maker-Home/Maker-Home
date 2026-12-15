<?php

declare(strict_types=1);

namespace App\Enums\SessionRequests;

/**
 * A day of the week that suits a person for a session (docs/design.md EVT-17), as calendar systems name
 * them, in the order of the week from Monday.
 */
enum Weekday: string
{
    /** Monday. */
    case Monday = 'monday';

    /** Tuesday. */
    case Tuesday = 'tuesday';

    /** Wednesday. */
    case Wednesday = 'wednesday';

    /** Thursday. */
    case Thursday = 'thursday';

    /** Friday. */
    case Friday = 'friday';

    /** Saturday. */
    case Saturday = 'saturday';

    /** Sunday. */
    case Sunday = 'sunday';
}
