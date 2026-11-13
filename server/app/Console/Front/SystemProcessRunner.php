<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Runs a program on this machine.
 */
final readonly class SystemProcessRunner implements ProcessRunner
{
    /**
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
}
