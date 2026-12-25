<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

/**
 * A public operation with no input.
 *
 * Its description, which every operation carries.
 */
final readonly class ReadSampleStatus
{
    /**
     * Up.
     */
    public function __invoke(): SampleStatus
    {
        return new SampleStatus(true);
    }
}
