<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Support\Recovery\RecoverySettings;
use PHPUnit\Framework\TestCase;

/**
 * The settings of recovery (docs/design.md PAY-21, D63): the retry days start at days 3 and 7, and a value
 * written to them is a short list of whole days, each after the one before.
 */
final class RecoverySettingsTest extends TestCase
{
    public function test_the_retry_days_start_at_days_3_and_7_and_pass_their_check(): void
    {
        $this->assertSame([3, 7], RecoverySettings::DEFAULT_RETRY_DAYS);
        $this->assertNull(RecoverySettings::retryDaysProblem(RecoverySettings::DEFAULT_RETRY_DAYS));
        $this->assertNull(RecoverySettings::retryDaysProblem([]), 'An empty list retries nothing.');
        $this->assertSame([3, 7], RecoverySettings::retryDays([3, 7]));
    }

    public function test_a_value_that_is_not_a_short_ascending_list_of_days_is_refused(): void
    {
        $this->assertNotNull(RecoverySettings::retryDaysProblem('3,7'));
        $this->assertNotNull(RecoverySettings::retryDaysProblem(['first' => 3]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem([7, 3]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem([3, 3]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem([0]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem([RecoverySettings::LATEST_RETRY_DAY + 1]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem([1, 2, 3, 4, 5, 6]));
        $this->assertNotNull(RecoverySettings::retryDaysProblem(['3']));
    }

    public function test_every_declaration_has_its_default(): void
    {
        $defaults = [];
        foreach (RecoverySettings::declarations() as $declaration) {
            $defaults[$declaration->name] = $declaration->default;
        }

        $this->assertSame([RecoverySettings::RETRY_DAYS => [3, 7], RecoverySettings::NEEDS_CONTACT_DAY => 7, RecoverySettings::FINAL_NOTICE_DAYS_BEFORE => 2, RecoverySettings::FINAL_NOTICE_BY_TEXT => false], $defaults);
    }
}
