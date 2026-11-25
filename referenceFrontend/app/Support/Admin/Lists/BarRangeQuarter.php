<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * One calendar quarter the Quarter mode of a range's panel offers by name ({@see BarRange}): choosing it
 * sets the range's own days, so it is sent as those days and never as a preset.
 */
final readonly class BarRangeQuarter
{
    /**
     * @param  string  $value  What the panel's quarter field sends with script off: "2026Q3".
     * @param  string  $label  Its name: "Q3 2026".
     * @param  string  $from  The range's first day field's value for it, `Y-m-d`.
     * @param  string  $until  The range's second day field's value for it, `Y-m-d`: its last day, or the day after where the range ends before a day.
     * @param  string  $days  The days it covers, as the bar says them: "Jul 1 – Sep 30".
     * @param  bool  $selected  Whether the address's days are exactly this quarter.
     */
    public function __construct(
        public string $value,
        public string $label,
        public string $from,
        public string $until,
        public string $days,
        public bool $selected,
    ) {}
}
