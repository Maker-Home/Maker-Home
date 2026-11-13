<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use Tests\Support\Api\SampleRecord;

/**
 * Remove a sample: an answer with no body.
 */
final readonly class RemoveSample
{
    /**
     * Nothing to say.
     *
     * @param  SampleRecord  $sampleId  The sample.
     */
    public function __invoke(SampleRecord $sampleId): null
    {
        return null;
    }
}
