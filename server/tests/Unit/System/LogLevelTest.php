<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Enums\System\LogLevel;
use Monolog\Level;
use PHPUnit\Framework\TestCase;

/**
 * The stored log's four levels, and how Monolog's eight are stored (docs/codingStandards.md, Logging).
 */
final class LogLevelTest extends TestCase
{
    public function test_monologs_levels_are_stored_as_the_one_of_the_four_they_mean(): void
    {
        $this->assertSame(LogLevel::Debug, LogLevel::fromMonolog(Level::Debug));
        $this->assertSame(LogLevel::Info, LogLevel::fromMonolog(Level::Notice));
        $this->assertSame(LogLevel::Warning, LogLevel::fromMonolog(Level::Warning));
        $this->assertSame(LogLevel::Error, LogLevel::fromMonolog(Level::Critical));
        $this->assertSame(LogLevel::Error, LogLevel::fromMonolog(Level::Emergency));
    }

    public function test_a_level_and_above_are_the_levels_at_least_as_serious(): void
    {
        $this->assertSame([LogLevel::Warning, LogLevel::Error], LogLevel::Warning->andAbove());
        $this->assertSame(LogLevel::cases(), LogLevel::Debug->andAbove());
    }
}
