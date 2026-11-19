<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use Carbon\CarbonImmutable;

/**
 * The jobs no worker has taken, at one moment (docs/design.md OPS-4): how many, and since when the one due
 * longest on a queue no worker is at has waited.
 */
final readonly class UntakenJobs
{
    /**
     * @param  int  $count  The jobs not claimed, and the claims that have lapsed.
     * @param  ?CarbonImmutable  $oldestSince  Since when the job due longest on a queue no worker is at has been due; null where none is.
     */
    public function __construct(
        public int $count,
        public ?CarbonImmutable $oldestSince,
    ) {}
}
