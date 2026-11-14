<?php

declare(strict_types=1);

namespace App\Support\System;

/**
 * What a process does when it ends however it ends (docs/design.md LOG-5, SEC-48, R128): a request PHP
 * stops at its time limit, or out of memory, and a worker's job ended at its limit never reach their own
 * `finally`, so what they hold is let go here. The system part's service provider registers one function
 * with PHP that runs these steps, once a process, and adds its own steps first: the default connection's
 * open transaction rolled back, so a line that waits for it is posted, then the alert's own. A part adds a
 * step for what it holds and takes it back once it has let go itself.
 *
 * Steps run in the order they were added, each once; one that throws stops none after it. A request the
 * web server ends from outside runs nothing here, and what it held lapses by its own time.
 */
final class ShutdownSteps
{
    /** @var array<int, \Closure(): void> The steps still to run, by the number each was added under. */
    private array $steps = [];

    /** The number the next step is added under. */
    private int $next = 0;

    /**
     * Add a step.
     *
     * @param  \Closure(): void  $step  What is done.
     * @return int The number to take it back by.
     */
    public function add(\Closure $step): int
    {
        $number = $this->next++;
        $this->steps[$number] = $step;

        return $number;
    }

    /**
     * Take a step back, once what it lets go has been let go another way.
     *
     * @param  int  $number  The number {@see add()} gave.
     */
    public function forget(int $number): void
    {
        unset($this->steps[$number]);
    }

    /**
     * Run every step, in order, each once.
     */
    public function run(): void
    {
        while ($this->steps !== []) {
            $number = array_key_first($this->steps);
            $step = $this->steps[$number];
            unset($this->steps[$number]);
            try {
                $step();
            } catch (\Throwable) {
                // The process is ending: the next step still runs, and the configured log has the rest.
            }
        }
    }
}
