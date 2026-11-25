<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * Which row of the table of presets a {@see DatePreset} is (docs/design.md ADM-1), as its first and last
 * day are worked out.
 */
enum DatePresetType: string
{
    /** Today alone. */
    case Today = 'today';

    /** The day before today alone. */
    case Yesterday = 'yesterday';

    /** A count of days, weeks, months or years back from today, today included. */
    case Count = 'count';

    /** From the first day of today's week, month, quarter or year to today. */
    case ToDate = 'toDate';

    /** The whole of today's week, month, quarter or year. */
    case This = 'this';

    /** The whole week, month, quarter or year before today's. */
    case Previous = 'previous';
}
