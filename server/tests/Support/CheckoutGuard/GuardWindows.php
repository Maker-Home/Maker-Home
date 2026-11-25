<?php

declare(strict_types=1);

namespace Tests\Support\CheckoutGuard;

use Carbon\CarbonImmutable;

/**
 * A window of the checkout guard of each test's own (docs/design.md SEC-12). The guard counts the
 * declines of every public form together in a window of an hour, in a working table the whole run shares,
 * and past its number closes public checkout for everybody: a test that meets the real guard would be
 * refused by what the run's earlier tests declined. So each such test stops its clock at a moment of its
 * own: noon of a day of its own, a year ahead of the run's start and a day after the last test's, past any
 * window but its own, and at noon, so a base that stands at noon of its day keeps it.
 */
final class GuardWindows
{
    /** The first day the moments are counted from, taken once in the run. */
    private static ?CarbonImmutable $firstDay = null;

    /** How many moments the run's tests have taken. */
    private static int $taken = 0;

    /**
     * The next test's own moment: five minutes past noon, UTC, of a day of its own.
     */
    public static function next(): CarbonImmutable
    {
        self::$firstDay ??= CarbonImmutable::now()->utc()->addYear()->startOfDay();

        return self::$firstDay->addDays(self::$taken++)->setTime(12, 5);
    }
}
