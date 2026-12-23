<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Runs a program on this machine.
 */
final readonly class SystemProcessRunner implements ProcessRunner
{
    /**
     * The runner for this machine.
     *
     * @param  array<string, string>  $environment  The front's own environment, which every program
     *                                              inherits, as `getenv()` gives it.
     */
    public function __construct(private array $environment) {}

    /**
     * Run a program on the front's own standard streams and wait for it.
     *
     * The program inherits the streams as they are, never as PHP's stream resources: handing a resource
     * to the program moves a file's shared position back to where PHP last recorded it, so with the
     * front's output sent to a file the program's lines and the front's would overwrite each other.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     * @param  array<string, string>  $environment  Variables to set for it, beside the front's own.
     * @return int The program's exit code; 127 when it could not be started.
     */
    #[\Override]
    public function run(array $command, string $workingDirectory, array $environment = []): int
    {
        $process = @proc_open($command, [], $pipes, $workingDirectory, array_merge($this->environment, $environment));
        if ($process === false) {
            return 127;
        }

        return proc_close($process);
    }

    /**
     * Run a program and keep what it writes to standard output; its standard error is the front's,
     * inherited as {@see self::run()} says.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     */
    #[\Override]
    public function capture(array $command, string $workingDirectory): ProcessOutput
    {
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, $workingDirectory, $this->environment);
        if ($process === false) {
            return new ProcessOutput(127, '');
        }
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return new ProcessOutput(proc_close($process), $output);
    }

    /**
     * Run several programs beside each other, each with its standard input empty, and its standard output
     * and standard error read as they come into one text, so that no program waits on a full pipe, and hand
     * on each one's output whole once it ends. Its standard error's lines stand among its output's in the
     * order they were read, which is near the order they were written and not always it.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  Each program and its arguments, where it runs, and variables to set for it.
     * @param  int  $atOnce  The most that run at one time; at least one.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place, what it gave, and the seconds it ran.
     */
    #[\Override]
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        $waiting = array_keys($programs);
        /** @var array<int, array{process: resource, pipes: array<int, resource>, output: string, began: int|float}> $running */
        $running = [];
        while ($waiting !== [] || $running !== []) {
            while ($waiting !== [] && count($running) < max(1, $atOnce)) {
                $place = array_shift($waiting);
                $program = $programs[$place];
                $began = hrtime(true);
                $process = @proc_open($program['command'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $program['workingDirectory'], array_merge($this->environment, $program['environment']));
                if ($process === false) {
                    $finished($place, new ProcessOutput(127, ''), 0.0);

                    continue;
                }
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $running[$place] = ['process' => $process, 'pipes' => [1 => $pipes[1], 2 => $pipes[2]], 'output' => '', 'began' => $began];
            }
            $read = [];
            foreach ($running as $run) {
                array_push($read, ...array_values($run['pipes']));
            }
            if ($read === []) {
                continue;
            }
            $write = null;
            $except = null;
            // A signal that wakes the wait early leaves the reads below to find nothing yet.
            @stream_select($read, $write, $except, 1);
            foreach ($running as $place => $run) {
                foreach ($run['pipes'] as $stream => $pipe) {
                    $chunk = fread($pipe, 65536);
                    if (is_string($chunk) && $chunk !== '') {
                        $running[$place]['output'] .= $chunk;
                    } elseif (feof($pipe)) {
                        fclose($pipe);
                        unset($running[$place]['pipes'][$stream]);
                    }
                }
                if ($running[$place]['pipes'] === []) {
                    $exit = proc_close($run['process']);
                    $finished($place, new ProcessOutput($exit, $running[$place]['output']), (hrtime(true) - $run['began']) / 1e9);
                    unset($running[$place]);
                }
            }
        }
    }
}
