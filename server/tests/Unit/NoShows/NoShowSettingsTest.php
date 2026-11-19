<?php

declare(strict_types=1);

namespace Tests\Unit\NoShows;

use App\Support\NoShows\NoShowSettings;
use PHPUnit\Framework\TestCase;

/**
 * The settings of the no-show policy (docs/design.md EVT-21): a year's window, blocks of 30, 60 and 90
 * days, none counted without a seat limit; a value of the block days is a short list of whole days, none
 * less than the one before; and the first is for the second step, the last for every later one.
 */
final class NoShowSettingsTest extends TestCase
{
    public function test_every_declaration_has_its_default(): void
    {
        $defaults = [];
        foreach (NoShowSettings::declarations() as $declaration) {
            $defaults[$declaration->name] = $declaration->default;
        }

        $this->assertSame([NoShowSettings::WINDOW_DAYS => 365, NoShowSettings::BLOCK_DAYS => [30, 60, 90], NoShowSettings::COUNTS_WITHOUT_SEAT_LIMIT => false, NoShowSettings::APPEAL_DAYS => 7], $defaults);
        $this->assertNull(NoShowSettings::blockDaysProblem(NoShowSettings::DEFAULT_BLOCK_DAYS));
    }

    public function test_a_value_of_the_block_days_that_is_not_a_short_list_of_days_none_less_than_the_one_before_is_refused(): void
    {
        $this->assertNull(NoShowSettings::blockDaysProblem([1]));
        $this->assertNull(NoShowSettings::blockDaysProblem([30, 30, 365]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem([]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem('30,60'));
        $this->assertNotNull(NoShowSettings::blockDaysProblem(['first' => 30]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem([60, 30]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem([0]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem([366]));
        $this->assertNotNull(NoShowSettings::blockDaysProblem(['30']));
        $this->assertNotNull(NoShowSettings::blockDaysProblem(array_fill(0, 11, 30)));
    }

    public function test_the_first_days_are_for_the_second_step_and_the_last_for_every_later_one(): void
    {
        $this->assertSame([30, 60, 90, 90], array_map(static fn (int $step): int => NoShowSettings::blockDays([30, 60, 90], $step), [2, 3, 4, 9]));
    }
}
