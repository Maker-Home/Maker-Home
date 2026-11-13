<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

/**
 * Starts a program on the front's own terminal without waiting for it, so the front keeps running while
 * it does: a signal sent to the front alone is handled at once ({@see BrowserStage}), where a program run
 * to its end would hold the handler back until it ended.
 *
 * A command is a list of words and never a shell line.
 */
interface ProcessStarter
{
    /**
     * Start a program on the front's standard streams.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     * @return \Closure(): ?int Asked each time: null while the program runs, then its exit code (128 plus
     *                          the signal for one ended by a signal; 127 when it could not be started).
     */
    public function start(array $command, string $workingDirectory): \Closure;
}
