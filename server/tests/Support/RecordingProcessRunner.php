<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;

/**
 * A process runner that starts nothing: it records each program it was asked to run and answers with the
 * exit codes a test lined up, zero when none is left, and with the output a test lined up for a capture.
 */
final class RecordingProcessRunner implements ProcessRunner
{
    /** @var list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}> */
    private array $runs = [];

    /**
     * @param  list<int>  $exitCodes  The exit codes to answer runs with, in order.
     * @param  list<ProcessOutput>  $captures  The answers to captures, in order.
     */
    public function __construct(
        private array $exitCodes = [],
        private array $captures = [],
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
