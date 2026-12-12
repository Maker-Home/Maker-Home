<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\SampleRepository;

/**
 * A call aimed at a sample, which only counts that it ran.
 */
final readonly class AimSample
{
    /**
     * @param  SampleRepository  $book  The samples, which count each run.
     */
    public function __construct(private SampleRepository $book) {}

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
