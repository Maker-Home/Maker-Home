<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

use App\Console\Front\SystemProcessRunner;

/**
 * Starts a program on this machine, inheriting the front's environment and its standard streams as they
 * are (as {@see SystemProcessRunner} runs one).
 */
final readonly class SystemProcessStarter implements ProcessStarter
{
    /**
     * Start a program and answer how it stands each time it is asked.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     * @return \Closure(): ?int Null while it runs, then its exit code.
     */
    #[\Override]
    public function start(array $command, string $workingDirectory): \Closure
    {
        $process = @proc_open($command, [], $pipes, $workingDirectory);
        if ($process === false) {
            return static fn (): int => 127;
        }
        $exitCode = null;

        return static function () use ($process, &$exitCode): ?int {
            if ($exitCode !== null) {
                return $exitCode;
            }
            $status = proc_get_status($process);
            if ($status['running']) {
                return null;
            }
            // The exit code is given once, by the first look after the end.
            $exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
            proc_close($process);

            return $exitCode;
        };
    }
}
