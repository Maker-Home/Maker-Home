<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * How a session's seats stand now (docs/design.md EVT-6), as the server works it out.
 */
enum SessionSeatsStatus: string
{
    /** Nobody registers here, so no seat is needed. */
    case NotNeeded = 'notNeeded';

    /** People register here and there is no limit. */
    case NoLimit = 'noLimit';

    /** More seats are left than the few the setting names. */
    case Many = 'many';

    /** Only a few seats are left. */
    case Few = 'few';

    /** No seat is left. */
    case Full = 'full';
}
