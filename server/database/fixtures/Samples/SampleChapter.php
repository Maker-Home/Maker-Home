<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * One chapter of the sample set. The loader asks each, in order, to make what it makes at the start of
 * the walk, then for the acts it does through the walk, then to make what follows the clock at the real
 * now. Each answers how many records of its own it made, and makes only what is not there.
 */
interface SampleChapter
{
    /**
     * The chapter's key.
     */
    public function key(): string;

    /**
     * What the chapter holds, as the command says it.
     */
    public function words(): string;

    /**
     * Make what the chapter makes at the start of the walk, with the clock there, in a transaction.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records it made.
     */
    public function start(SampleContext $context): int;

    /**
     * The acts of the chapter through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    public function actions(SampleContext $context): array;

    /**
     * Make what follows the clock, at the real now, in a transaction but for a chapter of many payers
     * ({@see SampleChapterOfManyPayers}): what a load after the first adds.
     *
     * @param  SampleContext  $context  The load.
     * @return int How many records it made.
     */
    public function catchUp(SampleContext $context): int;
}
