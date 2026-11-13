<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * A public operation with no input.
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
