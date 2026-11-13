<?php

declare(strict_types=1);

namespace Tests\Support\Scheduling;

/**
 * A job that does not declare itself schedulable, for the tests: it notes when it is made or run, which a
 * row naming it must never bring about.
 */
final class NotSchedulableJob
{
    /** Whether any instance was made in this process. */
    public static bool $made = false;

    /**
     * Note that it was made.
     */
    public function __construct()
    {
        self::$made = true;
    }

    /**
     * Note that it ran.
     */
    public function handle(): void
    {
        self::$made = true;
    }
}
