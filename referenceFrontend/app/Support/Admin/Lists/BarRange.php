<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * The panel of a range of days on the list's bar (docs/design.md ADM-1): its two day fields alone, or,
 * where the operation also takes a preset ({@see ListFilter::withPreset()}), on its left a radio for each preset and one for Custom range, all
 * sending the preset's field, Custom range sending it empty; on its right the days the chosen preset
 * covers today, or for Custom range its two day fields. Custom range is chosen while the address sets no
 * preset, so a range not set reads as an empty custom one.
 */
final readonly class BarRange
{
    /** What the mode of the range's own days says. */
    public const string CUSTOM = 'Custom range';

    /**
     * @param  ?string  $field  The operation's query field of the preset, which every mode's radio sends; null where it takes none.
     * @param  list<BarRangeMode>  $modes  A mode for each preset, in the order the contract lists them; none where it takes none.
     * @param  bool  $custom  Whether Custom range is chosen: the address sets no preset.
     * @param  list<BarField>  $days  The two day fields of Custom range.
     * @param  string  $year  Today's year, which the pill's words leave out of a day.
     * @param  bool  $lastDayIncluded  Whether the second day field is the last day the range includes, not the day it ends before.
     */
    public function __construct(
        public ?string $field,
        public array $modes,
        public bool $custom,
        public array $days,
        public string $year,
        public bool $lastDayIncluded,
    ) {}
}
