<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * What changing a sample answers: the sample, and facts about the run the tests read.
 */
final readonly class SampleChange
{
    /**
     * @param  SampleResource  $sample  The sample, as changed.
     * @param  int  $run  Which run of the operation's code this was, from 1.
     * @param  int  $transactionLevel  How deep in transactions the code ran.
     */
    public function __construct(
        public SampleResource $sample,
        public int $run,
        public int $transactionLevel,
    ) {}
}
