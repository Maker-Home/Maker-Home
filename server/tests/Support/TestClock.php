<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;

/**
 * The test's clock carried into a process of its own. A test that sets the clock, as the registrations' and
 * events' tests do in their setUp, starts its processes with the same moment, so what they do is judged by
 * the day and the hour the test built its records from, and not by the machine's.
 */
final class TestClock
{
    /**
     * The `php -r` code of a process, first setting its clock to the test's where the test set one.
     *
     * @param  string  $command  The `php -r` code, which loads the autoloader itself.
     */
    public static function carriedInto(string $command): string
    {
        if (! CarbonImmutable::hasTestNow()) {
            return $command;
        }
        $moment = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.uP');

        return 'require "vendor/autoload.php"; \\Carbon\\CarbonImmutable::setTestNow(\\Carbon\\CarbonImmutable::parse('.var_export($moment, true).')); \\Carbon\\Carbon::setTestNow(\\Carbon\\Carbon::parse('.var_export($moment, true).')); '.$command;
    }
}
