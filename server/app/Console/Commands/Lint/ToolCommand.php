<?php

declare(strict_types=1);

namespace App\Console\Commands\Lint;

use Illuminate\Console\Command;
use Illuminate\Process\Factory;

/**
 * A part of `mh lint` that runs one checking tool from the server's `vendor/bin` with this PHP, its
 * output shown as it comes.
 */
abstract class ToolCommand extends Command
{
    /**
     * Run the tool in the server's folder.
     *
     * @param  Factory  $processes  Laravel's process runner.
     * @param  list<string>  $arguments  The tool's path under the server folder, then its arguments.
     * @return int The tool's exit code.
     */
    protected function runTool(Factory $processes, array $arguments): int
    {
        $result = $processes->newPendingProcess()->path($this->laravel->basePath())
            ->forever()
            ->run([PHP_BINARY, ...$arguments], function (string $type, string $output): void {
                $this->output->write($output);
            });

        return (int) $result->exitCode();
    }
}
