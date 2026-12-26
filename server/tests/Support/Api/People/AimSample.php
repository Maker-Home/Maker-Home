<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\SampleRepository;

/**
 * A call aimed at a sample, which only counts that it ran.
 *
 * It exists only for the tests.
 */
final readonly class AimSample
{
    /**
     * @param  SampleRepository  $repository  The samples, which count each run.
     */
    public function __construct(private SampleRepository $repository) {}

    /**
     * Count the run.
     *
     * @param  AimSampleRequest  $request  The input.
     * @param  SampleRecord  $sampleId  The sample aimed at.
     */
    public function __invoke(AimSampleRequest $request, SampleRecord $sampleId): null
    {
        $this->repository->runs++;

        return null;
    }
}
