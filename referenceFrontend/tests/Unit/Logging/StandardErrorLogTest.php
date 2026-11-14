<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The frontend's log goes where the server's goes (docs/design.md LOG-7, R209): with the log set to the
 * container's output it is the process's standard error, and what a command prints on standard output
 * is its own answer and nothing else.
 */
final class StandardErrorLogTest extends TestCase
{
    public function test_with_the_log_set_to_the_containers_output_a_line_goes_to_standard_error_and_standard_output_is_the_commands_own(): void
    {
        $script = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; '
            .'$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '
            .'Illuminate\Support\Facades\Log::info("A line for the stream test"); echo "the command\'s own answer";';
        $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 3), ['MH_LOG_WRITE' => 'stdout', 'MH_LOG_LEVEL' => 'info']);

        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("the command's own answer", $process->getOutput());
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
