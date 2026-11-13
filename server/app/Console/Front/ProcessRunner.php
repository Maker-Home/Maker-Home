<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Runs another program for the front: artisan, PHPUnit, git, Composer, docker compose.
 *
 * A command is a list of words and never a shell line, so nothing a person types is read by a shell.
 */
interface ProcessRunner
{
    /**
     * Run a program on the front's own terminal and wait for it, so its output reaches the person as it
     * is written and a prompt of its own still works.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     * @param  array<string, string>  $environment  Variables to set for it, beside the front's own.
     * @return int The program's exit code; 127 when it could not be started.
     */
    public function run(array $command, string $workingDirectory, array $environment = []): int;

    /**
     * Run a program for its output. What it writes to standard error still reaches the person.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it runs.
     */
    public function capture(array $command, string $workingDirectory): ProcessOutput;
}
