<?php

/*
 * The PHPUnit bootstrap of the server's suites: a test run's entry point.
 *
 * It refuses to run in production, gives the run its own world (Tests\TestRun: a name, a temp
 * directory, a log, Laravel's storage, a master key, and later a database), then loads the autoloader.
 * The run starts before the autoloader so that nothing can read the temp directory first.
 */

declare(strict_types=1);
use Tests\TestRun;

if (getenv('MH_ENVIRONMENT') === 'production') {
    fwrite(STDERR, "The tests do not run in production.\n");
    exit(1);
}

require __DIR__.'/TestRun.php';
TestRun::start(__DIR__.'/testLog');

require __DIR__.'/../vendor/autoload.php';
