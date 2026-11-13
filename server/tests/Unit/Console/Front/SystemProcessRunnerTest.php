<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\SystemHostFacts;
use App\Console\Front\SystemProcessRunner;
use PHPUnit\Framework\TestCase;

final class SystemProcessRunnerTest extends TestCase
{
    public function test_the_programs_exit_code_and_environment_arrive_and_no_shell_reads_the_arguments(): void
    {
        $marker = sys_get_temp_dir().'/ran';
        $script = 'file_put_contents($argv[1], getenv("MH_PROBE") . "|" . $argv[2] . "|" . getcwd()); exit(3);';

        $exit = (new SystemProcessRunner(getenv()))->run(
            [PHP_BINARY, '-r', $script, $marker, '$(not a shell); `either`'],
            sys_get_temp_dir(),
            ['MH_PROBE' => 'given'],
        );

        $this->assertSame(3, $exit);
        $this->assertSame('given|$(not a shell); `either`|'.sys_get_temp_dir(), file_get_contents($marker));
    }

    public function test_a_capture_keeps_the_output_and_the_exit_code(): void
    {
        $captured = (new SystemProcessRunner(getenv()))->capture([PHP_BINARY, '-r', 'echo "listed"; exit(2);'], sys_get_temp_dir());

        $this->assertSame(2, $captured->exitCode);
        $this->assertSame('listed', $captured->output);
    }

    public function test_a_program_that_cannot_start_is_one_hundred_twenty_seven(): void
    {
        $this->assertSame(127, (new SystemProcessRunner(getenv()))->run(['/nonexistent/program'], sys_get_temp_dir()));
        $this->assertSame(127, (new SystemProcessRunner(getenv()))->capture(['/nonexistent/program'], sys_get_temp_dir())->exitCode);
    }

    public function test_the_host_facts_are_this_phps_and_this_processs(): void
    {
        $host = new SystemHostFacts(['MH_PROBE' => 'given', 'MH_EMPTY' => '']);

        $this->assertTrue($host->hasExtension('json'));
        $this->assertFalse($host->hasExtension('noSuchExtension'));
        $this->assertSame(PHP_BINARY, $host->phpBinary());
        $this->assertMatchesRegularExpression('/^\d+:\d+$/', (string) $host->userAndGroup());
        $this->assertSame('given', $host->variable('MH_PROBE'));
        $this->assertNull($host->variable('MH_EMPTY'));
    }
}
