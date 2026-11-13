<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Where the front writes: lines for the person on standard output, errors on standard error.
 */
final readonly class Terminal
{
    /**
     * @param  resource  $output  Standard output, or a memory stream in a test.
     * @param  resource  $errors  Standard error, or a memory stream in a test.
     */
    public function __construct(
        private mixed $output,
        private mixed $errors,
    ) {}

    /**
     * Write one line for the person.
     *
     * @param  string  $text  The line, without its line ending.
     */
    public function line(string $text = ''): void
    {
        fwrite($this->output, $text."\n");
    }

    /**
     * Write text as it is.
     *
     * @param  string  $text  The text.
     */
    public function write(string $text): void
    {
        fwrite($this->output, $text);
    }

    /**
     * Write one line on standard error.
     *
     * @param  string  $text  The line, without its line ending.
     */
    public function error(string $text): void
    {
        fwrite($this->errors, $text."\n");
    }
}
