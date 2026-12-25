<?php

/*
 * The PHPUnit bootstrap of the server's suites: a test run's entry point.
 *
 * It refuses to run in production, gives the run its own world (Tests\TestRun: a name, a temp
 * directory, a log, Laravel's storage, a master key, and later a database), then loads the autoloader.
 * The run starts before the autoloader so that nothing can read the temp directory first. Production is
 * what App\Enums\EnvironmentName says it is, so an unset or unknown MH_ENVIRONMENT refuses too; that one
 * file is loaded on its own, ahead of the autoloader. The run's log is a file in its temp directory,
 * MH_LOG_FILE with MH_LOG_WRITE=file, copied to tests/testLog when the run ends.
 */

declare(strict_types=1);
use App\Enums\EnvironmentName;
use Tests\TestRun;

require __DIR__.'/../app/Enums/EnvironmentName.php';
$environment = getenv('MH_ENVIRONMENT');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null) === EnvironmentName::Production) {
    fwrite(STDERR, "The tests do not run in production: MH_ENVIRONMENT is local on a developer's machine.\n");
    exit(1);
}

require __DIR__.'/TestRun.php';
TestRun::start(__DIR__.'/testLog');

require __DIR__.'/../vendor/autoload.php';
