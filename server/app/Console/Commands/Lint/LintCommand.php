<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh lint`: Pint, Larastan, the standards test and the check of the dependencies for known
 * vulnerabilities (SEC-27), each run whatever the one before found, so one run shows everything.
 *
 * It fails when any of them does. The check of the dependencies is handed the kept reports the front
 * found fresh, and a report of npm's that `mh` made where npm is ({@see DependenciesCommand}). The advisory
 * databases are asked once a day: a report kept under `storage/testing/dependencies/` for the lock files as
 * they are, less than a day old, is read in place of asking; the front's `KeptAudits` keeps them.
 */
#[Signature('mh:lint {--fix : Let Pint rewrite the files} {--npm-report= : The browser tests\' npm audit report, made where npm is, for the check of the dependencies} {--kept=* : An audit whose kept report the front found fresh, for the check of the dependencies}')]
#[Description('Check the code: Pint, Larastan, the standards test and the dependencies')]
final class LintCommand extends Command
{
    /**
     * Run the four checks.
     */
    public function handle(): int
    {
        $failed = [];
        $parts = [
            'pint' => ['mh:lint:pint', $this->option('fix') === true ? ['--fix' => true] : []],
            'larastan' => ['mh:lint:larastan', []],
            'standards' => ['mh:lint:standards', []],
            'dependencies' => ['mh:lint:dependencies', ['--kept' => (array) $this->option('kept'), ...(is_string($this->option('npm-report')) ? ['--npm-report' => $this->option('npm-report')] : [])]],
        ];
        foreach ($parts as $part => [$command, $parameters]) {
            $this->info("mh lint {$part}");
            if ($this->call($command, $parameters) !== self::SUCCESS) {
                $failed[] = $part;
            }
        }
        if ($failed !== []) {
            $this->error('mh lint: '.implode(', ', $failed).' found problems.');

            return self::FAILURE;
        }
        $this->info('mh lint: clean.');

        return self::SUCCESS;
    }
}
