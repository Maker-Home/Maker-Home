<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * What a load made of one chapter of the sample set, how long it took, and why any step of it failed.
 */
final readonly class ChapterCount
{
    /**
     * @param  string  $chapter  The chapter, by its key.
     * @param  string  $words  What it holds, as the command says it.
     * @param  int  $made  How many of its records this load made.
     * @param  float  $seconds  The seconds this load spent on it.
     * @param  list<string>  $troubles  Why each step of it that failed failed, the step undone and the load gone on; empty when none did.
     */
    public function __construct(
        public string $chapter,
        public string $words,
        public int $made,
        public float $seconds,
        public array $troubles = [],
    ) {}
}
