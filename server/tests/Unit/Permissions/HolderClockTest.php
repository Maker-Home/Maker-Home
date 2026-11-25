<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Permissions\Holders\HolderClock;

/**
 * The world of the table of holders is loaded at the same place in the week on any day the tables are run: the
 * Tuesday of the clock's week at noon where the organization is, whatever day, hour, month or year the clock
 * stands at and whatever the organization's time zone, so the same cells are measured on any day.
 */
final class HolderClockTest extends TestCase
{
    /**
     * Days the tables may be run on, each from the machine's moment, in zones east and west of the meridian.
     *
     * @return array<string, array{0: \Closure(CarbonImmutable): CarbonImmutable, 1: string}>
     */
    public static function days(): array
    {
        $days = [
            'today' => static fn (CarbonImmutable $now): CarbonImmutable => $now,
            'a month ahead' => static fn (CarbonImmutable $now): CarbonImmutable => $now->addMonthNoOverflow(),
            'the last day of a month' => static fn (CarbonImmutable $now): CarbonImmutable => $now->endOfMonth()->setTime(15, 0),
            'a Sunday' => static fn (CarbonImmutable $now): CarbonImmutable => $now->next(CarbonInterface::SUNDAY)->setTime(20, 0),
            'the first second of a day' => static fn (CarbonImmutable $now): CarbonImmutable => $now->addDays(3)->startOfDay(),
            'the last second of a week' => static fn (CarbonImmutable $now): CarbonImmutable => $now->endOfWeek(CarbonInterface::SUNDAY)->startOfSecond(),
            'a year ahead' => static fn (CarbonImmutable $now): CarbonImmutable => $now->addYearNoOverflow(),
        ];
        $cases = [];
        foreach (['America/New_York', 'Pacific/Auckland', 'Etc/UTC'] as $zone) {
            foreach ($days as $name => $day) {
                $cases[$name.' in '.$zone] = [$day, $zone];
            }
        }

        return $cases;
    }

    /**
     * @param  \Closure(CarbonImmutable): CarbonImmutable  $day  The moment the tables are run at, from the machine's.
     */
    #[DataProvider('days')]
    public function test_the_world_is_loaded_on_the_tuesday_of_the_clocks_week_at_noon(\Closure $day, string $zone): void
    {
        $at = $day(CarbonImmutable::now($zone));

        $loaded = HolderClock::loadedAt($at, new \DateTimeZone($zone))->setTimezone($zone);

        $this->assertSame([CarbonInterface::TUESDAY, '12:00:00'], [$loaded->dayOfWeekIso, $loaded->format('H:i:s')]);
        $this->assertSame($at->startOfWeek(CarbonInterface::MONDAY)->toDateString(), $loaded->startOfWeek(CarbonInterface::MONDAY)->toDateString());
        $this->assertSame($loaded->toIso8601String(), HolderClock::loadedAt($at->startOfWeek(CarbonInterface::MONDAY), new \DateTimeZone($zone))->setTimezone($zone)->toIso8601String());
    }
}
