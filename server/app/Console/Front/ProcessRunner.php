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

    /**
     * Run several programs beside each other, at most `$atOnce` at a time, each one's standard output and
     * standard error kept together and apart from every other's, and hand each one's result on as it ends,
     * in the order they end, so one program's lines never mix with another's.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  Each program and its arguments, where it runs, and variables to set for it beside the front's own.
     * @param  int  $atOnce  The most that run at one time; at least one.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place in the list, what it wrote and its exit code (127 when it could not be started), and the seconds it ran.
     */
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void;
}
