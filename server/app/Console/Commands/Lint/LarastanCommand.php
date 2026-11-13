<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint larastan`: the code checker over the server's code at level 8, with no baseline
 * (phpstan.neon).
 */
#[Signature('mh:lint:larastan')]
#[Description('Check the code with Larastan at level 8')]
final class LarastanCommand extends ToolCommand
{
    /**
     * Run Larastan.
     *
     * @param  Factory  $processes  Laravel's process runner.
     */
    public function handle(Factory $processes): int
    {
        return $this->runTool($processes, ['vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G']);
    }
}
