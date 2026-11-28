<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;

/**
 * A pretend runner that keeps a file's last line as it stood when each program ran, to see what a kill
 * at that program would leave behind; it answers through a {@see RecordingProcessRunner}.
 */
final class SnapshottingProcessRunner implements ProcessRunner
{
    /** @var array<string, string> The file's last line when each command line ran. */
    private array $lastLines = [];

    /**
     * @param  RecordingProcessRunner  $inner  Answers and records.
     * @param  string  $file  The file whose last line is kept.
     */
    public function __construct(private RecordingProcessRunner $inner, private string $file) {}

    /**
     * Keep the file's last line, then run.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     * @param  array<string, string>  $environment  The variables it would get.
     */
    #[\Override]
    public function run(array $command, string $workingDirectory, array $environment = []): int
    {
        $lines = is_file($this->file) ? array_values(array_filter(explode("\n", (string) file_get_contents($this->file)))) : [];
        $this->lastLines[implode(' ', $command)] = $lines === [] ? '' : $lines[count($lines) - 1];

        return $this->inner->run($command, $workingDirectory, $environment);
    }

    /**
     * Capture through the inner runner.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     */
    #[\Override]
    public function capture(array $command, string $workingDirectory): ProcessOutput
    {
        return $this->inner->capture($command, $workingDirectory);
    }

    /**
     * Run beside each other through the inner runner.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  The programs.
     * @param  int  $atOnce  The most that run at one time.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place, what it gave, and the seconds it ran.
     */
    #[\Override]
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        $this->inner->captureEach($programs, $atOnce, $finished);
    }

    /**
     * The file's last line when a command line ran.
     *
     * @param  string  $commandLine  The command, as one line.
     * @return ?string Null when that command never ran.
     */
    public function lastLineAt(string $commandLine): ?string
    {
        return $this->lastLines[$commandLine] ?? null;
    }
}
