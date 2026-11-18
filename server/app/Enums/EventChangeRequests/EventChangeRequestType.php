<?php

declare(strict_types=1);

namespace App\Enums\EventChangeRequests;

/**
 * What an instructor asks of a class they teach (docs/design.md EVT-11): to move it, to other times or
 * another area or both, or to cancel it.
 */
enum EventChangeRequestType: string
{
    /** Move it: new meetings, another area, or both. */
    case Move = 'move';

    /** Cancel it. */
    case Cancel = 'cancel';
}
