<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * What a program that was run for its output gave back.
 */
final readonly class ProcessOutput
{
    /**
     * @param  int  $exitCode  The program's exit code; 127 when it could not be started.
     * @param  string  $output  Everything it wrote to standard output.
     */
    public function __construct(
        public int $exitCode,
        public string $output,
    ) {}
}
