<?php

declare(strict_types=1);

namespace App\Enums\SessionChangeRequests;

/**
 * What an instructor asks of a session they teach (docs/design.md EVT-11): to move it, to other times or
 * another area or both, or to cancel it.
 */
enum SessionChangeRequestType: string
{
    /** Move it: another time, other areas, or both. */
    case Move = 'move';

    /** Cancel it. */
    case Cancel = 'cancel';
}
