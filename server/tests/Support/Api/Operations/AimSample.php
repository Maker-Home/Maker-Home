<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use Tests\Support\Api\SampleBook;
use Tests\Support\Api\SampleRecord;

/**
 * A call aimed at a sample, which only counts that it ran.
 */
final readonly class AimSample
{
    /**
     * @param  SampleBook  $book  The samples, which count each run.
     */
    public function __construct(private SampleBook $book) {}

    /**
     * Count the run.
     *
     * @param  AimSampleRequest  $request  The input.
     * @param  SampleRecord  $sampleId  The sample aimed at.
     */
    public function __invoke(AimSampleRequest $request, SampleRecord $sampleId): null
    {
        $this->book->runs++;

        return null;
    }
}
