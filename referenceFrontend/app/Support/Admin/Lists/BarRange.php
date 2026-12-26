<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * The panel of a range of days on the list's bar (ADM-1): its two day fields alone, or,
 * where the operation also takes a preset ({@see ListFilter::withPreset()}), on its left a radio for each
 * mode, every one sending the preset's field: Today, Yesterday; Last, with a number and a unit; Period to
 * date, This period and Previous period, each a group of four; Quarter, with the last four whole quarters
 * by name; and Custom range, sending it empty. On its right the days the chosen mode covers today, or for
 * Custom range its two day fields. With script off, Last sends {@see LAST} beside its number and unit and
 * Quarter sends {@see QUARTER} beside its quarter, in fields named after the preset's with
 * {@see COUNT}, {@see UNIT} and {@see QUARTER_FIELD} added, which {@see ListReader} makes into the one
 * preset or the quarter's days; they never reach the API. With script (assets/listBar.js) the same is made
 * before Apply. Custom range is chosen while the address sets no preset and its days are no quarter offered.
 */
final readonly class BarRange
{
    /** What the mode of the range's own days says. */
    public const string CUSTOM = 'Custom range';

    /** The value the radio of Last sends with script off. */
    public const string LAST = 'last';

    /** The value the radio of Quarter sends with script off. */
    public const string QUARTER = 'quarter';

    /** What is added to the preset's field to name the field of Last's number. */
    public const string COUNT = 'Count';

    /** What is added to the preset's field to name the field of Last's unit. */
    public const string UNIT = 'Unit';

    /** What is added to the preset's field to name the field of Quarter's quarter. */
    public const string QUARTER_FIELD = 'Quarter';

    /** The number Last opens at. */
    public const string OPENING_COUNT = '30';

    /** The unit Last opens at. */
    public const string OPENING_UNIT = 'Days';

    /**
     * @param  ?string  $field  The operation's query field of the preset, which every mode's radio sends; null where it takes none.
     * @param  list<BarRangeMode>  $modes  A mode for each named preset, Today and Yesterday first, then the groups; none where it takes none.
     * @param  bool  $custom  Whether Custom range is chosen.
     * @param  list<BarField>  $days  The two day fields of Custom range.
     * @param  string  $year  Today's year, which the pill's words leave out of a day.
     * @param  bool  $lastDayIncluded  Whether the second day field is the last day the range includes, not the day it ends before.
     * @param  string  $today  Today, `Y-m-d`, from which script counts the days of Last as the number and unit change.
     * @param  bool  $last  Whether Last is chosen.
     * @param  string  $count  Last's number.
     * @param  string  $unit  Last's unit, as a preset spells it: `Days`.
     * @param  string  $lastDays  The days Last covers today at its number and unit.
     * @param  list<BarRangeQuarter>  $quarters  The quarters Quarter offers, the latest first.
     * @param  bool  $quarter  Whether Quarter is chosen: the address's days are one of its quarters.
     * @param  array<string, int>  $units  The units Last offers, as a preset spells them, each with the most its number may be there, so no count covers more days than the operation takes.
     */
    public function __construct(
        public ?string $field,
        public array $modes,
        public bool $custom,
        public array $days,
        public string $year,
        public bool $lastDayIncluded,
        public string $today = '',
        public bool $last = false,
        public string $count = self::OPENING_COUNT,
        public string $unit = self::OPENING_UNIT,
        public string $lastDays = '',
        public array $quarters = [],
        public bool $quarter = false,
        public array $units = DatePreset::MOST_COUNTS,
    ) {}

    /**
     * The most Last's number may be at its unit as drawn.
     */
    public function mostCount(): int
    {
        return $this->units[$this->unit] ?? DatePreset::MOST_COUNT;
    }

    /**
     * The modes of one group, in their order.
     *
     * @param  string  $group  The group's heading; empty for the modes drawn alone.
     * @return list<BarRangeMode>
     */
    public function group(string $group): array
    {
        return array_values(array_filter($this->modes, static fn (BarRangeMode $mode): bool => $mode->group === $group));
    }

    /**
     * The headings of the groups of modes, in their order.
     *
     * @return list<string>
     */
    public function groups(): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (BarRangeMode $mode): string => $mode->group, $this->modes), static fn (string $group): bool => $group !== '')));
    }

    /**
     * The days the chosen mode covers today, for the line beside the modes; null for Custom range.
     */
    public function chosenDays(): ?string
    {
        foreach ($this->modes as $mode) {
            if ($mode->checked) {
                return $mode->days;
            }
        }
        foreach ($this->quarters as $quarter) {
            if ($this->quarter && $quarter->selected) {
                return $quarter->days;
            }
        }

        return $this->last ? $this->lastDays : null;
    }
}
