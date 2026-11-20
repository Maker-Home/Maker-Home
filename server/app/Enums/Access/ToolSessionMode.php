<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * How a tool's sessions run (docs/design.md ACC-9): set for each tool, and copied to a session when an
 * allowed check opens it, so a later change to the tool changes no open session.
 */
enum ToolSessionMode: string
{
    /**
     * On only, for a set time: a scan by the holder at the reader that opened it, allowed again, runs it
     * for the tool's time from that moment; the reader's Done, its timer or the limit ends it.
     */
    case OnOnly = 'onOnly';

    /**
     * On and off: a scan by the holder at the reader that opened it ends it, as Done, the reader's timer or
     * the limit do. A new tool starts here.
     */
    case OnAndOff = 'onAndOff';
}
