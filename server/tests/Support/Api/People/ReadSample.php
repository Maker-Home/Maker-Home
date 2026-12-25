<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use Tests\Support\Api\SampleRecord;

/**
 * Read one sample.
 *
 * A sample record of the tests, read by its id as any record is.
 */
final readonly class ReadSample
{
    /**
     * The sample, as the caller may see it.
     *
     * @param  SampleRecord  $sampleId  The sample the path named.
     */
    public function __invoke(SampleRecord $sampleId): SampleResource
    {
        return SampleResource::of($sampleId);
    }
}
