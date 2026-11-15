<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Who an event is for (docs/design.md EVT-2, EVT-12, R570): everyone, or members. It is part of who can
 * come, which a course states for every class of it and a general event states for itself. Whether an
 * event is private is a fact of the event apart from this.
 */
enum EventAudience: string
{
    /** Anyone may see it on the calendar. */
    case Everyone = 'everyone';

    /** Members in good standing or in grace see it whole; anyone else is given it in a short form, and may not register. */
    case Members = 'members';
}
