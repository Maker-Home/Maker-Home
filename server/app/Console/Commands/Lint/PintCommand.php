<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint pint`: Laravel's formatter over the server's code (pint.json: the Laravel preset plus
 * `declare(strict_types=1)`). It only reports, unless told to fix.
 */
#[Signature('mh:lint:pint {--fix : Rewrite the files instead of only reporting}')]
#[Description('Check the formatting with Pint')]
final class PintCommand extends ToolCommand
{
    /**
     * Run Pint.
     *
     * @param  Factory  $processes  Laravel's process runner.
     */
    public function handle(Factory $processes): int
    {
        return $this->runTool($processes, $this->option('fix') === true ? ['vendor/bin/pint'] : ['vendor/bin/pint', '--test']);
    }
}
