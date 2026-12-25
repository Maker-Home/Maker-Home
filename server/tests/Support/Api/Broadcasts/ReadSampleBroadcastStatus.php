<?php

declare(strict_types=1);

namespace Tests\Support\Api\Broadcasts;

use Tests\Support\Api\People\SampleStatus;

/**
 * An operation with no input whose folder is the tag broadcasts, so a sample route declared by its path asks a
 * permission of the area messages.
 *
 * It answers that it is up, and changes nothing.
 */
final readonly class ReadSampleBroadcastStatus
{
    /**
     * Up.
     */
    public function __invoke(): SampleStatus
    {
        return new SampleStatus(true);
    }
}
