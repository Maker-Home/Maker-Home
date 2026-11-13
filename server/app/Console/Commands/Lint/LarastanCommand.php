<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Process\Factory;

/**
 * `mh lint larastan`: the code checker over the server's code at level 8, with no baseline
 * (phpstan.neon), and then the frontend's own over the frontend, with its own phpstan.neon, which is
 * as strict. It fails when either does.
 */
#[Signature('mh:lint:larastan')]
#[Description('Check the code with Larastan at level 8')]
final class LarastanCommand extends ToolCommand
{
    /**
     * Run Larastan.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  FrontendCheckout  $frontend  The frontend's folder.
     */
    public function handle(Factory $processes, FrontendCheckout $frontend): int
    {
        $larastan = ['vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G'];
        $server = $this->runTool($processes, $larastan);
        $front = $this->runFrontendTool($processes, $frontend, $larastan, bootsTheApp: true);

        return $server !== self::SUCCESS ? $server : $front;
    }
}
