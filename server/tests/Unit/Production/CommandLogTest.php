<?php

declare(strict_types=1);

namespace Tests\Unit\Production;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A process's log goes to standard error, and a command's standard output is its answer and nothing
 * else (docs/design.md LOG-7, R209, OPS-35): on a production host every command runs through docker
 * compose exec with the log set to the container's output, and what a command such as mh backup decrypt
 * prints is the data a person sends to a file. A request is a process like any other.
 */
final class CommandLogTest extends TestCase
{
    public function test_on_the_command_line_the_log_goes_to_standard_error_and_what_the_command_prints_is_its_own(): void
    {
        $script = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; '
            .'$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '
            .'Illuminate\Support\Facades\Log::info("A line for the stream test"); echo "PGDMP the command\'s own bytes";';
        $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 3), ['MH_LOG_WRITE' => 'stdout', 'MH_LOG_LEVEL' => 'info']);

        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("PGDMP the command's own bytes", $process->getOutput());
        $this->assertStringContainsString('A line for the stream test', $process->getErrorOutput());
    }

    public function test_the_containers_output_is_standard_error_whatever_kind_of_process_reads_the_setting(): void
    {
        $configuration = (string) file_get_contents(dirname(__DIR__, 3).'/config/logging.php');

        $this->assertStringNotContainsString('PHP_SAPI', $configuration, 'A request is a process like any other.');
        $this->assertStringNotContainsString('php://stdout', $configuration);
        $this->assertStringContainsString("'stream' => 'php://stderr'", $configuration);
    }
}
