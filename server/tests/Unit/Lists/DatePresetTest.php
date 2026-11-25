<?php

declare(strict_types=1);

namespace Tests\Unit\Lists;

use App\Support\Lists\DatePreset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A preset of days covers its days counted from the day taken as today, both ends included
 * (docs/design.md ADM-1): each value for a day in the middle of its periods; a count of months or years
 * from a day its month lacks, and from a leap day; the week from Sunday; a quarter and a year turning over;
 * and the values the pattern refuses.
 */
final class DatePresetTest extends TestCase
{
    /**
     * Each day taken as today, with the first and last day of each preset.
     *
     * @return array<string, array{0: string, 1: array<string, array{0: string, 1: string}>}>
     */
    public static function days(): array
    {
        return [
            // A Wednesday in the middle of the second quarter.
            'mid-period' => ['2027-05-12', [
                'today' => ['2027-05-12', '2027-05-12'],
                'yesterday' => ['2027-05-11', '2027-05-11'],
                'last1Days' => ['2027-05-12', '2027-05-12'],
                'last14Days' => ['2027-04-29', '2027-05-12'],
                'last2Weeks' => ['2027-04-29', '2027-05-12'],
                'last6Months' => ['2026-11-13', '2027-05-12'],
                'last1Years' => ['2026-05-13', '2027-05-12'],
                'weekToDate' => ['2027-05-09', '2027-05-12'],
                'monthToDate' => ['2027-05-01', '2027-05-12'],
                'quarterToDate' => ['2027-04-01', '2027-05-12'],
                'yearToDate' => ['2027-01-01', '2027-05-12'],
                'thisWeek' => ['2027-05-09', '2027-05-15'],
                'thisMonth' => ['2027-05-01', '2027-05-31'],
                'thisQuarter' => ['2027-04-01', '2027-06-30'],
                'thisYear' => ['2027-01-01', '2027-12-31'],
                'lastWeek' => ['2027-05-02', '2027-05-08'],
                'lastMonth' => ['2027-04-01', '2027-04-30'],
                'lastQuarter' => ['2027-01-01', '2027-03-31'],
                'lastYear' => ['2026-01-01', '2026-12-31'],
            ]],
            'the last of March' => ['2027-03-31', [
                'last1Months' => ['2027-03-01', '2027-03-31'],
                'lastMonth' => ['2027-02-01', '2027-02-28'],
            ]],
            'the last of March in a leap year' => ['2028-03-31', [
                'last1Months' => ['2028-03-01', '2028-03-31'],
            ]],
            'a leap day' => ['2028-02-29', [
                'last1Years' => ['2027-03-01', '2028-02-29'],
                'last1Months' => ['2028-01-30', '2028-02-29'],
            ]],
            'a Sunday' => ['2027-05-09', [
                'weekToDate' => ['2027-05-09', '2027-05-09'],
                'thisWeek' => ['2027-05-09', '2027-05-15'],
                'lastWeek' => ['2027-05-02', '2027-05-08'],
            ]],
            'a Saturday' => ['2027-05-15', [
                'weekToDate' => ['2027-05-09', '2027-05-15'],
            ]],
            'the first day of a quarter' => ['2027-07-01', [
                'quarterToDate' => ['2027-07-01', '2027-07-01'],
                'thisQuarter' => ['2027-07-01', '2027-09-30'],
                'lastQuarter' => ['2027-04-01', '2027-06-30'],
            ]],
            'the first of a year' => ['2027-01-01', [
                'yesterday' => ['2026-12-31', '2026-12-31'],
                'lastWeek' => ['2026-12-20', '2026-12-26'],
                'lastMonth' => ['2026-12-01', '2026-12-31'],
                'lastQuarter' => ['2026-10-01', '2026-12-31'],
                'lastYear' => ['2026-01-01', '2026-12-31'],
                'yearToDate' => ['2027-01-01', '2027-01-01'],
                'last3Months' => ['2026-10-02', '2027-01-01'],
            ]],
        ];
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $expected
     */
    #[DataProvider('days')]
    public function test_each_preset_covers_its_days_counted_from_today(string $today, array $expected): void
    {
        $found = [];
        foreach (array_keys($expected) as $value) {
            $preset = DatePreset::tryParse($value);
            $this->assertNotNull($preset, $value);
            $this->assertSame($value, $preset->value);
            $found[$value] = $preset->days($today);
        }

        $this->assertSame($expected, $found);
    }

    public function test_a_value_that_is_no_preset_is_refused(): void
    {
        foreach (['last0Days', 'last1000Days', 'last07Days', 'last7days', 'thisDay', 'last7Day', ''] as $value) {
            $this->assertNull(DatePreset::tryParse($value), $value);
        }
        $this->assertNotNull(DatePreset::tryParse('last999Years'));
    }

    public function test_a_day_not_written_as_one_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatePreset::tryParse('today')?->days('2027-02-30');
    }
}
