<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * What a load made of one chapter of the sample set, and how long it took.
 */
final readonly class ChapterCount
{
    /**
     * @param  string  $chapter  The chapter, by its key.
     * @param  string  $words  What it holds, as the command says it.
     * @param  int  $made  How many of its records this load made.
     * @param  float  $seconds  The seconds this load spent on it.
     */
    public function __construct(
        public string $chapter,
        public string $words,
        public int $made,
        public float $seconds,
    ) {}
}
