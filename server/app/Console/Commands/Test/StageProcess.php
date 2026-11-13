<?php

declare(strict_types=1);

namespace App\Console\Commands\Test;

/**
 * One program a browser stage runs beside itself ({@see StageCommand}): started with no terminal and the
 * holder's own environment, unless the command sets its own with `env -i`; what it writes, output and
 * errors both, kept in a file of the stage's temp directory; stopped with SIGTERM and, if it lingers,
 * killed. A command is a list of words, never a shell line.
 *
 * Its life is tied to the holder's: it is started under `setpriv --pdeathsig`, which asks the kernel to
 * send it SIGTERM the moment the process that started it ends, however that ends, so a holder killed
 * outright or out of memory leaves no server or worker running behind it.
 */
final class StageProcess
{
    /** How often a wait looks again, in microseconds. */
    private const int LOOK_EVERY = 50_000;

    /** What every program is started under: SIGTERM to it when its starter ends. */
    private const array TIED_TO_STARTER = ['setpriv', '--pdeathsig', 'TERM', '--'];

    /** The exit code, once the program has ended. */
    private ?int $exitCode = null;

    /**
     * @param  string  $name  What the program is, for a person: `the server`.
     * @param  resource  $process  The running program.
     * @param  string  $outputFile  Where what it writes is kept.
     */
    private function __construct(
        public readonly string $name,
        private mixed $process,
        public readonly string $outputFile,
    ) {}

    /**
     * Start a program.
     *
     * @param  string  $name  What it is, for a person.
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $directory  Where it runs.
     * @param  string  $outputFile  Where what it writes is kept, appended to.
     *
     * @throws \RuntimeException When it cannot be started.
     */
    public static function start(string $name, array $command, string $directory, string $outputFile): self
    {
        $process = @proc_open([...self::TIED_TO_STARTER, ...$command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outputFile, 'a'], 2 => ['file', $outputFile, 'a']], $pipes, $directory);
        if ($process === false) {
            throw new \RuntimeException("The stage could not start {$name}.");
        }

        return new self($name, $process, $outputFile);
    }

    /**
     * Whether the program is still running: asked of the system each time.
     *
     * @phpstan-impure
     */
    public function isRunning(): bool
    {
        if ($this->exitCode !== null) {
            return false;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return true;
        }
        // The exit code is given once, by the first look after the end.
        $this->exitCode = $status['exitcode'];

        return false;
    }

    /**
     * Wait for the program to end.
     *
     * @return int Its exit code; -1 when the platform could not say.
     */
    public function wait(): int
    {
        while ($this->isRunning()) {
            usleep(self::LOOK_EVERY);
        }

        return $this->exitCode ?? -1;
    }

    /**
     * Stop the program: SIGTERM, then SIGKILL if it is still running after a grace time. Nothing when it
     * has ended already.
     *
     * @param  float  $graceSeconds  How long it is given to end by itself.
     */
    public function stop(float $graceSeconds): void
    {
        if (! $this->isRunning()) {
            return;
        }
        proc_terminate($this->process, SIGTERM);
        $deadline = microtime(true) + $graceSeconds;
        while ($this->isRunning() && microtime(true) < $deadline) {
            usleep(self::LOOK_EVERY);
        }
        if ($this->isRunning()) {
            proc_terminate($this->process, SIGKILL);
            $this->wait();
        }
    }

    /**
     * The last lines the program wrote, for a person to see why it failed.
     *
     * @param  int  $lines  How many.
     */
    public function lastLines(int $lines = 15): string
    {
        $text = is_file($this->outputFile) ? (string) @file_get_contents($this->outputFile) : '';
        $kept = array_slice(array_values(array_filter(explode("\n", $text), static fn (string $line): bool => trim($line) !== '')), -$lines);

        return $kept === [] ? '(it wrote nothing)' : implode("\n", $kept);
    }
}
