<?php

declare(strict_types=1);

namespace App\Enums\System;

use Monolog\Level;

/**
 * The levels of a stored log line, as the contract names them (docs/codingStandards.md, Logging): what
 * a developer follows one request by, what an admin might look for, what was refused or retried, and
 * an operation that failed. Monolog's finer levels are stored as the one of these they mean.
 */
enum LogLevel: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';

    /**
     * The level a Monolog level is stored as: a notice is information, and everything above a warning
     * is an error.
     *
     * @param  Level  $level  Monolog's level.
     */
    public static function fromMonolog(Level $level): self
    {
        return match ($level) {
            Level::Debug => self::Debug,
            Level::Info, Level::Notice => self::Info,
            Level::Warning => self::Warning,
            Level::Error, Level::Critical, Level::Alert, Level::Emergency => self::Error,
        };
    }

    /**
     * Where the level stands: a higher number is more serious.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Debug => 0,
            self::Info => 1,
            self::Warning => 2,
            self::Error => 3,
        };
    }

    /**
     * This level and every one more serious.
     *
     * @return list<self>
     */
    public function andAbove(): array
    {
        return array_values(array_filter(self::cases(), fn (self $level): bool => $level->rank() >= $this->rank()));
    }
}
