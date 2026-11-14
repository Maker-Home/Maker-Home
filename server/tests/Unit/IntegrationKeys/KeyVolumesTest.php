<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Services\IntegrationKeys\KeyVolumes;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use PHPUnit\Framework\TestCase;

/**
 * How a key's day is judged against its norm (docs/design.md SEC-28): far above when its calls pass the
 * factor times its calls a day over its history, and times one call a day when the norm is less; never
 * with fewer days of history than the least.
 */
final class KeyVolumesTest extends TestCase
{
    public function test_a_day_is_far_above_only_past_the_factor_times_the_norm(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(200, 140, 7, 10), 'Two hundred is ten times twenty a day.');
        $this->assertTrue(KeyVolumes::isFarAbove(201, 140, 7, 10));
        $this->assertFalse(KeyVolumes::isFarAbove(59, 280, 14, 3));
        $this->assertTrue(KeyVolumes::isFarAbove(61, 280, 14, 3));
    }

    public function test_a_norm_under_one_call_a_day_is_taken_as_one(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(10, 1, 28, 10), 'A key nearly never used does not alert on a handful of calls.');
        $this->assertTrue(KeyVolumes::isFarAbove(11, 0, 28, 10));
    }

    public function test_too_few_days_of_history_are_never_judged(): void
    {
        $this->assertFalse(KeyVolumes::isFarAbove(100000, 6, IntegrationKeySettings::LEAST_HISTORY_DAYS - 1, 2));
        $this->assertTrue(KeyVolumes::isFarAbove(100000, 7, IntegrationKeySettings::LEAST_HISTORY_DAYS, 2));
    }
}
