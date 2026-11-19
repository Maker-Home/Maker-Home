<?php

declare(strict_types=1);

namespace Tests\Unit\Lists;

use App\Enums\Lists\DatePreset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A preset of days covers its days counted from the day taken as today, both ends included
 * (docs/design.md ADM-1): at the edges of a month and of a year, on a leap day, and on the first of March,
 * where thirty days reach back into February in a leap year and into January otherwise.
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
            'the first of a year' => ['2027-01-01', [
                'today' => ['2027-01-01', '2027-01-01'],
                'yesterday' => ['2026-12-31', '2026-12-31'],
                'last7Days' => ['2026-12-26', '2027-01-01'],
                'last30Days' => ['2026-12-03', '2027-01-01'],
                'thisMonth' => ['2027-01-01', '2027-01-31'],
                'lastMonth' => ['2026-12-01', '2026-12-31'],
            ]],
            'the last of a year' => ['2027-12-31', [
                'today' => ['2027-12-31', '2027-12-31'],
                'yesterday' => ['2027-12-30', '2027-12-30'],
                'last7Days' => ['2027-12-25', '2027-12-31'],
                'last30Days' => ['2027-12-02', '2027-12-31'],
                'thisMonth' => ['2027-12-01', '2027-12-31'],
                'lastMonth' => ['2027-11-01', '2027-11-30'],
            ]],
            'the last of a month' => ['2027-04-30', [
                'yesterday' => ['2027-04-29', '2027-04-29'],
                'thisMonth' => ['2027-04-01', '2027-04-30'],
                'lastMonth' => ['2027-03-01', '2027-03-31'],
            ]],
            'the first of a month' => ['2027-05-01', [
                'yesterday' => ['2027-04-30', '2027-04-30'],
                'thisMonth' => ['2027-05-01', '2027-05-31'],
                'lastMonth' => ['2027-04-01', '2027-04-30'],
            ]],
            'a leap day' => ['2028-02-29', [
                'yesterday' => ['2028-02-28', '2028-02-28'],
                'last7Days' => ['2028-02-23', '2028-02-29'],
                'last30Days' => ['2028-01-31', '2028-02-29'],
                'thisMonth' => ['2028-02-01', '2028-02-29'],
                'lastMonth' => ['2028-01-01', '2028-01-31'],
            ]],
            'the first of March in a leap year' => ['2028-03-01', [
                'yesterday' => ['2028-02-29', '2028-02-29'],
                'last30Days' => ['2028-02-01', '2028-03-01'],
                'lastMonth' => ['2028-02-01', '2028-02-29'],
            ]],
            'the first of March in another year' => ['2027-03-01', [
                'yesterday' => ['2027-02-28', '2027-02-28'],
                'last30Days' => ['2027-01-31', '2027-03-01'],
                'lastMonth' => ['2027-02-01', '2027-02-28'],
            ]],
            'the last of March' => ['2027-03-31', [
                'lastMonth' => ['2027-02-01', '2027-02-28'],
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
        foreach (array_keys($expected) as $preset) {
            $found[$preset] = DatePreset::from($preset)->days($today);
        }

        $this->assertSame($expected, $found);
    }

    public function test_a_day_not_written_as_one_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DatePreset::Today->days('2027-02-30');
    }
}
