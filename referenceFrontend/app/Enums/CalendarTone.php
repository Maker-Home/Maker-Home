<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The colour of a small mark on a line of the calendar: the session's type (a class, a drop-in, the
 * organization's own category), what it asks of a person, and a move or a canceling. Each is the kit's
 * own light badge.
 */
enum CalendarTone: string
{
    /** A class. */
    case Teaching = 'teaching';

    /** Open to anyone who comes, or something that is the person's own. */
    case Open = 'open';

    /** Anything else, such as the organization's own category or an age line. */
    case Plain = 'plain';

    /** Something to heed: a thing the person lacks, or a session that was moved. */
    case Lacking = 'lacking';

    /** A session that was canceled. */
    case Stopped = 'stopped';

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
            self::Stopped => 'badge bg-danger-lt',
        };
    }
}
