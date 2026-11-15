<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * One place in a text to mark as matching the words searched (docs/design.md ADM-13): where it starts and
 * how long it is, both counted in characters, never in bytes.
 */
final readonly class SearchMark
{
    /**
     * @param  int  $start  The character it starts at, from 0.
     * @param  int  $length  How many characters it marks, from 1.
     *
     * @throws \InvalidArgumentException When it starts before the text or marks nothing.
     */
    public function __construct(
        public int $start,
        public int $length,
    ) {
        if ($start < 0 || $length < 1) {
            throw new \InvalidArgumentException('A mark starts within its text and marks at least one character.');
        }
    }
}
