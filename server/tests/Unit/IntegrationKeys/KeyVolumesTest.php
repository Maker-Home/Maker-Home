<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Services\IntegrationKeys\KeyVolumes;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use PHPUnit\Framework\TestCase;

/**
 * How a key's day is judged against its norm (docs/design.md SEC-28): far above when its calls pass the
 * factor times its calls a day over the days of its history that had a call, and times one call a day
 * when the norm is less; never with fewer days of history than the least.
 */
final class KeyVolumesTest extends TestCase
{
    public function test_a_day_is_far_above_only_past_the_factor_times_the_norm(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(200, 140, 7, 7, 10, 0), 'Two hundred is ten times twenty a day.');
        $this->assertTrue(KeyVolumes::isFarAbove(201, 140, 7, 7, 10, 0));
        $this->assertFalse(KeyVolumes::isFarAbove(59, 280, 14, 14, 3, 0));
        $this->assertTrue(KeyVolumes::isFarAbove(61, 280, 14, 14, 3, 0));
    }

    public function test_the_norm_is_over_the_days_that_had_a_call(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(30, 60, 2, 28, 10, 0), 'Two runs of thirty in the history make a norm of thirty, not of two a day.');
        $this->assertFalse(KeyVolumes::isFarAbove(300, 60, 2, 28, 10, 0));
        $this->assertTrue(KeyVolumes::isFarAbove(301, 60, 2, 28, 10, 0));
    }

    public function test_a_norm_under_one_call_a_day_is_taken_as_one(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(10, 1, 1, 28, 10, 0), 'A key nearly never used does not alert on a handful of calls.');
        $this->assertTrue(KeyVolumes::isFarAbove(11, 0, 0, 28, 10, 0));
    }

    public function test_a_history_with_no_call_takes_the_norm_from_the_newest_earlier_day_that_had_one(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(300, 0, 0, 28, 10, 30), 'A run of thirty a month before makes a norm of thirty.');
        $this->assertTrue(KeyVolumes::isFarAbove(301, 0, 0, 28, 10, 30));
        $this->assertFalse(KeyVolumes::isFarAbove(30, 60, 2, 28, 10, 1), 'Days of history with a call give the norm, and the day before them none.');
    }

    public function test_too_few_days_of_history_are_never_judged(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(100000, 6, 6, IntegrationKeySettings::LEAST_HISTORY_DAYS - 1, 2, 0));
        $this->assertTrue(KeyVolumes::isFarAbove(100000, 7, 7, IntegrationKeySettings::LEAST_HISTORY_DAYS, 2, 0));
    }

    public function test_the_rows_are_kept_for_the_history_and_the_days_a_run_catches_up(): void
    {
        $this->assertSame(28 + KeyVolumes::CATCH_UP_DAYS, KeyVolumes::daysKept(28));
    }
}
