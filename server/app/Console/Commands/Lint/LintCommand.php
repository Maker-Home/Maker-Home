<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `mh lint`: Pint, Larastan and the standards test, each run whatever the one before found, so one run
 * shows everything; it fails when any of them does.
 */
#[Signature('mh:lint {--fix : Let Pint rewrite the files}')]
#[Description('Check the code: Pint, Larastan and the standards test')]
final class LintCommand extends Command
{
    /**
     * Run the three checks.
     */
    public function handle(): int
    {
        $failed = [];
        $parts = [
            'pint' => ['mh:lint:pint', $this->option('fix') === true ? ['--fix' => true] : []],
            'larastan' => ['mh:lint:larastan', []],
            'standards' => ['mh:lint:standards', []],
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
