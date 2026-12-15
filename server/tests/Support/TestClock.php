<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;

/**
 * The test's clock carried into a process of its own. A test that sets the clock, as the registrations' and
 * sessions' tests do in their setUp, starts its processes at the same moment, so what they do is judged by the
 * day and the hour the test built its records from, and not by the machine's. A process's clock then runs on
 * from that moment as a real one does, so two processes that act one after the other act at two moments.
 */
final class TestClock
{
    /**
     * The `php -r` code of a process, first setting its clock to run on from the test's, where the test set one.
     *
     * @param  string  $command  The `php -r` code, which loads the autoloader itself.
     */
    public static function carriedInto(string $command): string
    {
        if (! CarbonImmutable::hasTestNow()) {
            return $command;
        }
        $ahead = (int) round(((float) CarbonImmutable::now()->format('U.u') - microtime(true)) * 1_000_000);

        return 'require "vendor/autoload.php"; \\Carbon\\Carbon::setTestNow(static fn (\\Carbon\\CarbonInterface $real): \\Carbon\\CarbonInterface => $real->copy()->addMicroseconds('.$ahead.')); '.$command;
    }
}
