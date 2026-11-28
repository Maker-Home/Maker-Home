<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;

/**
 * A process runner that starts nothing: it records each program it was asked to run and answers with the
 * exit codes a test lined up, zero when none is left, and with the output a test lined up for a capture.
 * Programs run beside each other are recorded and answered one after another, in the order given, each
 * with the next exit code and the next output lined up for them.
 */
final class RecordingProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}> */
    private array $runs = [];

    /** @var list<int> How many at once each run beside each other was given. */
    private array $atOnce = [];

    /**
     * @param  list<int>  $exitCodes  The exit codes to answer runs with, in order.
     * @param  list<ProcessOutput>  $captures  The answers to captures, in order.
     * @param  list<string>  $eachOutputs  What programs run beside each other print, in order.
     */
    public function __construct(
        private array $exitCodes = [],
        private array $captures = [],
        private array $eachOutputs = [],
    ) {}

    /**
     * Record the run and answer with the next exit code.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     * @param  array<string, string>  $environment  The variables it would get.
     */
    #[\Override]
    public function run(array $command, string $workingDirectory, array $environment = []): int
    {
        $this->runs[] = ['command' => $command, 'workingDirectory' => $workingDirectory, 'environment' => $environment];

        return array_shift($this->exitCodes) ?? 0;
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
        $this->runs[] = ['command' => $command, 'workingDirectory' => $workingDirectory, 'environment' => []];

        return array_shift($this->captures) ?? new ProcessOutput(0, '');
    }

    /**
     * Record each program in the order given, and hand each on as it ends, in that order, with the next
     * exit code and the next output lined up, none when none is left.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  The programs.
     * @param  int  $atOnce  The most that would run at one time, which is kept.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place, what it gave, and the seconds it ran.
     */
    #[\Override]
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        $this->atOnce[] = $atOnce;
        foreach ($programs as $place => $program) {
            $this->runs[] = $program;
            $finished($place, new ProcessOutput(array_shift($this->exitCodes) ?? 0, array_shift($this->eachOutputs) ?? ''), 0.0);
        }
    }

    /**
     * How many programs at once each run beside each other was given, in order.
     *
     * @return list<int>
     */
    public function atOnce(): array
    {
        return $this->atOnce;
    }

    /**
     * Every run and capture asked for, in order.
     *
     * @return list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>
     */
    public function runs(): array
    {
        return $this->runs;
    }

    /**
     * Each run's command as one line, for a short assertion.
     *
     * @return list<string>
     */
    public function commandLines(): array
    {
        return array_map(static fn (array $run): string => implode(' ', $run['command']), $this->runs);
    }
}
