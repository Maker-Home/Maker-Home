<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * When a repeat ends, the three choices of the repeat form's "Ends" as the usual calendars offer them
 * (docs/design.md EVT-15): never, on a day, or after a number of occurrences, sent as a recurrence with
 * neither end, with `until`, or with `count`.
 */
enum RepeatEnd: string
{
    /** It never ends: the server keeps its events made a set time ahead. */
    case Never = 'never';

    /** It ends on a day, whose events are made. */
    case On = 'on';

    /** It ends after a number of occurrences, this event counted. */
    case After = 'after';
}
