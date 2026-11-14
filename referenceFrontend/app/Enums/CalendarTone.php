<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The colour of a small mark on a line of the calendar: the event's kind (a class, a drop-in, the
 * organization's own category), and what it asks of a person. Each is the kit's own light badge.
 */
enum CalendarTone: string
{
    /** A class or a course. */
    case Teaching = 'teaching';

    /** Open to anyone who comes, or something that is the person's own. */
    case Open = 'open';

    /** Anything else, such as the organization's own category or an age line. */
    case Plain = 'plain';

    /** Something the person lacks, such as a certification a class needs. */
    case Lacking = 'lacking';

    /**
     * The badge's classes.
     */
    public function classes(): string
    {
        return match ($this) {
            self::Teaching => 'badge bg-primary-lt',
            self::Open => 'badge bg-success-lt',
            self::Plain => 'badge bg-secondary-lt',
            self::Lacking => 'badge bg-warning-lt',
        };
    }
}
