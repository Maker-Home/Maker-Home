<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\RandomSource;

/**
 * A random source that gives the same sequence every run, for tests that need repeatable ids and tokens.
 *
 * Bytes come from a SHA-256 stream over the seed and a counter, so two sources with one seed agree and
 * every call moves the sequence on. Bytes queued with {@see queue()} come out first, for a test that needs
 * one exact value.
 */
final class FixedRandomSource implements RandomSource
{
    private int $counter = 0;

    private string $buffer = '';

    private string $queued = '';

    /**
     * @param  string  $seed  What the sequence is made from.
     */
    public function __construct(private readonly string $seed = 'FixedRandomSource') {}

    /**
     * Make these bytes the next ones given out.
     *
     * @param  string  $bytes  The exact bytes.
     */
    public function queue(string $bytes): void
    {
        $this->queued .= $bytes;
    }

    /**
     * The next bytes of the sequence.
     *
     * @param  int  $length  How many, at least one.
     *
     * @throws \ValueError When the length is below one.
     */
    #[\Override]
    public function bytes(int $length): string
    {
        if ($length < 1) {
            throw new \ValueError('The length must be at least one.');
        }
        $fromTaskList = substr($this->queued, 0, $length);
        $this->queued = substr($this->queued, strlen($fromTaskList));
        $needed = $length - strlen($fromTaskList);
        while (strlen($this->buffer) < $needed) {
            $this->buffer .= hash('sha256', $this->seed.':'.$this->counter, true);
            $this->counter++;
        }
        $fromStream = substr($this->buffer, 0, $needed);
        $this->buffer = substr($this->buffer, $needed);

        return $fromTaskList.$fromStream;
    }

    /**
     * The next integer of the sequence in a closed range.
     *
     * @param  int  $minimum  The smallest value.
     * @param  int  $maximum  The largest value.
     *
     * @throws \ValueError When the maximum is below the minimum.
     */
    #[\Override]
    public function integer(int $minimum, int $maximum): int
    {
        if ($maximum < $minimum) {
            throw new \ValueError('The maximum is below the minimum.');
        }
        $span = $maximum - $minimum + 1;
        $unpacked = unpack('J', $this->bytes(8));
        $value = (is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0) & PHP_INT_MAX;

        return $span <= 0 ? $minimum + $value : $minimum + ($value % $span);
    }
}
