<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * A preset of a list's range of days (ADM-1), one value of the pattern the contract's
 * `datePreset` states: `today` or `yesterday`; `last<N>Days`, `last<N>Weeks`, `last<N>Months` or
 * `last<N>Years`, N from 1 to 999; a period to date, `weekToDate` to `yearToDate`; the whole period,
 * `thisWeek` to `thisYear`; or the whole one before it, `lastWeek` to `lastYear`. It parses a value and
 * says its name; {@see PresetDays} gives the days it covers.
 */
final readonly class DatePreset
{
    /** Every value taken, as the contract states it. */
    public const string PATTERN = '/^(today|yesterday|(this|last)(Week|Month|Quarter|Year)|(week|month|quarter|year)ToDate|last[1-9][0-9]{0,2}(Days|Weeks|Months|Years))$/';

    /** The most a count of units may be. */
    public const int MOST_COUNT = 999;

    /** The units of a count, as a value spells them, with the words the bar says for each. */
    public const array COUNT_UNITS = ['Days' => 'days', 'Weeks' => 'weeks', 'Months' => 'months', 'Years' => 'years'];

    /** The most a count of each unit may be, as a value spells the unit, where a list takes any span. */
    public const array MOST_COUNTS = ['Days' => self::MOST_COUNT, 'Weeks' => self::MOST_COUNT, 'Months' => self::MOST_COUNT, 'Years' => self::MOST_COUNT];

    /** The periods of a preset by period, as a value spells them. */
    public const array PERIODS = ['Week', 'Month', 'Quarter', 'Year'];

    /** The most days one of each unit or period can cover, as a value spells it. */
    private const array LONGEST_DAYS = ['Days' => 1, 'Weeks' => 7, 'Months' => 31, 'Years' => 366, 'Week' => 7, 'Month' => 31, 'Quarter' => 92, 'Year' => 366];

    /**
     * @param  string  $value  The value, as the operation takes it.
     * @param  DatePresetType  $type  Which of the table's rows it is.
     * @param  string  $unit  `Days`, `Weeks`, `Months` or `Years` for a count; `Week`, `Month`, `Quarter` or `Year` for a period; empty for today and yesterday.
     * @param  int  $count  How many units a count covers; 1 for every other value.
     */
    private function __construct(
        public string $value,
        public DatePresetType $type,
        public string $unit,
        public int $count,
    ) {}

    /**
     * The preset a value names; null where it names none.
     */
    public static function tryParse(string $value): ?self
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }

        return match (true) {
            $value === 'today' => new self($value, DatePresetType::Today, '', 1),
            $value === 'yesterday' => new self($value, DatePresetType::Yesterday, '', 1),
            preg_match('/^last([0-9]+)([A-Za-z]+)$/', $value, $count) === 1 => new self($value, DatePresetType::Count, $count[2], (int) $count[1]),
            str_ends_with($value, 'ToDate') => new self($value, DatePresetType::ToDate, ucfirst(substr($value, 0, -6)), 1),
            str_starts_with($value, 'this') => new self($value, DatePresetType::This, substr($value, 4), 1),
            default => new self($value, DatePresetType::Previous, substr($value, 4), 1),
        };
    }

    /**
     * The preset a value the code itself names: `thisMonth`, a list's opening range.
     *
     * @throws \InvalidArgumentException When it names no preset.
     */
    public static function of(string $value): self
    {
        return self::tryParse($value) ?? throw new \InvalidArgumentException("{$value} is no preset of days.");
    }

    /**
     * The count's value: `last14Days`; null where the count or the unit is not one a preset takes.
     *
     * @param  string  $count  The number, as typed.
     * @param  string  $unit  The unit, as a value spells it.
     */
    public static function count(string $count, string $unit): ?self
    {
        return preg_match('/^[1-9][0-9]{0,2}$/', $count) === 1 ? self::tryParse('last'.$count.$unit) : null;
    }

    /**
     * The most days the preset can cover, whatever day it is read on, both ends included: 1 for today, 31
     * for a month, 92 for a quarter, 366 for a year, and a count's number times its unit's most.
     */
    public function longestDays(): int
    {
        return $this->unit === '' ? 1 : self::LONGEST_DAYS[$this->unit] * $this->count;
    }

    /**
     * The most a count of each unit may be where a list takes at most `$mostDays` days, so that no count
     * can cover more: 92 days take 92 days, 13 weeks or 2 months. A unit of which not one fits is left out.
     *
     * @param  ?int  $mostDays  The most days the list takes; null where it takes any.
     * @return array<string, int> The most count, by the unit as a value spells it.
     */
    public static function mostCounts(?int $mostDays): array
    {
        if ($mostDays === null) {
            return self::MOST_COUNTS;
        }
        $most = [];
        foreach (array_keys(self::MOST_COUNTS) as $unit) {
            $count = min(self::MOST_COUNT, intdiv($mostDays, self::of('last1'.$unit)->longestDays()));
            if ($count > 0) {
                $most[$unit] = $count;
            }
        }

        return $most;
    }

    /**
     * What the preset is called, in the bar's list of modes and on its pill: "Last 14 days", "Quarter to
     * date", "Last quarter".
     */
    public function label(): string
    {
        $period = strtolower($this->unit);

        return match ($this->type) {
            DatePresetType::Today => 'Today',
            DatePresetType::Yesterday => 'Yesterday',
            DatePresetType::Count => 'Last '.$this->count.' '.($this->count === 1 ? substr($period, 0, -1) : $period),
            DatePresetType::ToDate => $this->unit.' to date',
            DatePresetType::This => 'This '.$period,
            DatePresetType::Previous => 'Last '.$period,
        };
    }
}
