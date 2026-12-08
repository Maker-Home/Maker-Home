<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;

/**
 * A recording process runner whose pretend `go build` writes a program into the folder it is told to,
 * `bin/.building/` of the folder it runs in, as the real one does, so what the caller does with the built
 * files can be seen.
 */
final readonly class GoBuildingProcessRunner implements ProcessRunner
{
    /**
     * @param  RecordingProcessRunner  $recorded  What records each run and answers it.
     */
    public function __construct(private RecordingProcessRunner $recorded) {}

    /**
     * Record the run; a `go build` also writes `rtspBarcodeReader` where it is told.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     * @param  array<string, string>  $environment  The variables it would get.
     */
    #[\Override]
    public function run(array $command, string $workingDirectory, array $environment = []): int
    {
        if (array_slice($command, 0, 2) === ['go', 'build']) {
            file_put_contents($workingDirectory.'/bin/.building/rtspBarcodeReader', 'built');
        }

        return $this->recorded->run($command, $workingDirectory, $environment);
    }

    /**
     * Record the capture and answer with the next lined-up output.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     */
    #[\Override]
    public function capture(array $command, string $workingDirectory): ProcessOutput
    {
        return $this->recorded->capture($command, $workingDirectory);
    }

    /**
     * Record each program, as {@see RecordingProcessRunner::captureEach()} does.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  The programs.
     * @param  int  $atOnce  The most that would run at one time.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place, what it gave, and the seconds it ran.
     */
    #[\Override]
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        $this->recorded->captureEach($programs, $atOnce, $finished);
    }

    /**
     * Every run and capture asked for, in order.
     *
     * @return list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>
     */
    public function runs(): array
    {
        return $this->recorded->runs();
    }

    /**
     * Each run's command as one line.
     *
     * @return list<string>
     */
    public function commandLines(): array
    {
        return $this->recorded->commandLines();
    }
}
