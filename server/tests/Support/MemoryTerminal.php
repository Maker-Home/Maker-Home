<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\Terminal;

/**
 * A terminal whose two streams are kept in memory, for a test to read back.
 */
final readonly class MemoryTerminal
{
    /** The terminal to hand to the front. */
    public Terminal $terminal;

    /** @var resource */
    private mixed $output;

    /** @var resource */
    private mixed $errors;

    /**
     * Open the two memory streams.
     *
     * @throws \RuntimeException When a stream cannot be opened.
     */
    public function __construct()
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        if ($output === false || $errors === false) {
            throw new \RuntimeException('A memory stream could not be opened.');
        }
        $this->output = $output;
        $this->errors = $errors;
        $this->terminal = new Terminal($output, $errors);
    }

    /**
     * Everything written for the person.
     */
    public function output(): string
    {
        return (string) stream_get_contents($this->output, -1, 0);
    }

    /**
     * Everything written on standard error.
     */
    public function errors(): string
    {
        return (string) stream_get_contents($this->errors, -1, 0);
    }
}
