<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Test;

use App\Console\Commands\Test\StageProcess;
use PHPUnit\Framework\TestCase;

/**
 * A program the stage starts gives its exit code and what it wrote, is stopped when it runs on, and never
 * outlives the process that started it.
 */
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

    public function test_a_program_does_not_outlive_the_process_that_started_it_however_that_ends(): void
    {
        $pidFile = $this->folder.'/program.pid';
        $starter = proc_open([
            PHP_BINARY, '-r', 'require $argv[1]; App\Console\Commands\Test\StageProcess::start("the sample", [PHP_BINARY, "-r", "file_put_contents(\$argv[1], getmypid()); while (true) { usleep(10000); }", "--", $argv[2]], $argv[3], $argv[3]."/sample.out"); while (true) { usleep(10000); }',
            '--', dirname(__DIR__, 5).'/vendor/autoload.php', $pidFile, $this->folder,
        ], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->folder.'/starter.err', 'a']], $pipes);
        $this->assertNotFalse($starter);
        $pid = (int) $this->awaitFile($pidFile);
        $this->assertTrue($this->isAlive($pid));

        // Killed outright: no shutdown code of its own runs.
        proc_terminate($starter, SIGKILL);
        proc_close($starter);

        $deadline = microtime(true) + 10.0;
        while ($this->isAlive($pid) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFalse($this->isAlive($pid), 'the program ended with its starter');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/stageProcess'.bin2hex(random_bytes(4));
        mkdir($this->folder, 0700);
    }

    /**
     * Wait for a file to be written and answer what it holds.
     *
     * @param  string  $file  The file.
     */
    private function awaitFile(string $file): string
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $text = @file_get_contents($file);
            if (is_string($text) && $text !== '') {
                return $text;
            }
            usleep(20_000);
        }
        $this->fail('The program never wrote '.$file.': '.@file_get_contents($this->folder.'/starter.err'));
    }

    /**
     * Whether a process runs: it exists and is not a zombie waiting to be reaped. Asked each time.
     *
     * @param  int  $pid  The process.
     *
     * @phpstan-impure
     */
    private function isAlive(int $pid): bool
    {
        $state = @file_get_contents('/proc/'.$pid.'/stat');

        return is_string($state) && preg_match('/^\d+ \(.*\) Z /s', $state) !== 1;
    }
}
