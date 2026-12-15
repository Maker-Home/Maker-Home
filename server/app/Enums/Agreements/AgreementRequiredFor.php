<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * What an agreement is required for (docs/design.md AGR-4, CNT-7): each asks it of everyone it is for, beside
 * what an area lists for one place (ACC-30).
 */
enum AgreementRequiredFor: string
{
    /** Joining asks it before paying, and a membership whose cover begins after the day it was set stays pending until it is signed (MEM-4, MEM-6). */
    case Membership = 'membership';

    /** Every session, of a class or an event, asks it at registration, at purchase and at check-in, wherever it is held, except one held online (AGR-5, AGR-6). */
    case Events = 'events';

    /** Every door and tool asks it, through the access decision (ACC-2). */
    case Access = 'access';
}
