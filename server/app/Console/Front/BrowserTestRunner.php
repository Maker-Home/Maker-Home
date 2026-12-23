<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Runs the browser tests for `mh test e2e`: builds the stage, runs Playwright and takes the stage down
 * (docs/codingStandards.md, Browser tests).
 *
 * The browser stage's part supplies the class `App\Console\Front\E2e\BrowserStage`, implementing this,
 * with the constructor `(Workplace $workplace, ProcessRunner $processes, Terminal $terminal)`; `mh` makes
 * it when the class exists. Without it `mh test e2e` says there is no runner of the browser tests and
 * fails.
 */
interface BrowserTestRunner
{
    /**
     * Run the browser tests.
     *
     * @param  ?string  $project  One project, such as `portal`; every project when null.
     * @param  list<string>  $passThrough  Further arguments for Playwright.
     * @return int Playwright's exit code.
     */
    public function run(?string $project, array $passThrough): int;
}
