<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What changing a sample answers: the sample, and facts about the run the tests read.
 */
final readonly class SampleChange
{
    /**
     * @param  SampleAnswer  $sample  The sample, as changed.
     * @param  int  $run  Which run of the operation's code this was, from 1.
     * @param  int  $transactionLevel  How deep in transactions the code ran.
     */
    public function __construct(
        public SampleAnswer $sample,
        public int $run,
        public int $transactionLevel,
    ) {}
}
