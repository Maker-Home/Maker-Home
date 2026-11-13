<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Test;

use App\Console\Commands\Test\StageProcess;
use PHPUnit\Framework\TestCase;

final class StageProcessTest extends TestCase
{
    private string $folder;

    public function test_a_program_that_ends_gives_its_exit_code_and_keeps_what_it_wrote(): void
    {
        $process = StageProcess::start('the sample', [PHP_BINARY, '-r', 'fwrite(STDOUT, "first\n"); fwrite(STDERR, "second\n"); exit(3);'], $this->folder, $this->folder.'/sample.out');

        $this->assertSame(3, $process->wait());
        $this->assertFalse($process->isRunning());
        $this->assertSame("first\nsecond", $process->lastLines());
        $this->assertSame('second', $process->lastLines(1));
    }

    public function test_a_program_that_runs_on_is_stopped(): void
    {
        $process = StageProcess::start('the sample', [PHP_BINARY, '-r', 'while (true) { usleep(10000); }'], $this->folder, $this->folder.'/sample.out');
        $this->assertTrue($process->isRunning());

        $process->stop(5.0);

        $this->assertFalse($process->isRunning());
        $this->assertSame('(it wrote nothing)', $process->lastLines());
    }

    public function test_a_program_that_cannot_be_started_is_refused_with_its_name(): void
    {
        $this->expectExceptionMessage('The stage could not start the sample.');
        StageProcess::start('the sample', [PHP_BINARY], $this->folder.'/gone', $this->folder.'/gone/sample.out');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/stageProcess'.bin2hex(random_bytes(4));
        mkdir($this->folder, 0700);
    }
}
