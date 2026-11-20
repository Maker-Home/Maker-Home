<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * One act of the sample set's walk: what a chapter does at a moment of the year, which the loader runs
 * with the clock at that moment, in a transaction of its own unless its chapter writes for many payers
 * ({@see SampleChapterOfManyPayers}).
 */
final readonly class SampleAction
{
    /**
     * @param  \DateTimeImmutable  $moment  When it happens; the loader runs one dated after the real now at the real now.
     * @param  string  $chapter  The chapter it belongs to, by its key.
     * @param  \Closure(): int  $act  What it does; it answers how many records of its chapter it made.
     */
    public function __construct(
        public \DateTimeImmutable $moment,
        public string $chapter,
        public \Closure $act,
    ) {}
}
