<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Who a session is for (docs/design.md EVT-2, EVT-12, R570): everyone, or members. It is part of who can
 * come, which a program states for every session of it. Whether a
 * session is private is a fact of the session apart from this.
 */
enum ProgramAudience: string
{
    /** Anyone may see it on the calendar. */
    case Everyone = 'everyone';

    /** Members in good standing or in grace see it whole; anyone else is given it in a short form, and may not register. */
    case Members = 'members';
}
