<?php

declare(strict_types=1);

namespace App\Support\DirectorySyncs;

use App\Enums\DirectorySyncs\DirectorySyncProblem;
use Carbon\CarbonImmutable;

/**
 * How a directory sync's last run finished (docs/design.md SLK-4): when, and what stopped it.
 */
final readonly class DirectorySyncRun
{
    /**
     * @param  CarbonImmutable  $syncedAt  When it finished, in UTC.
     * @param  ?DirectorySyncProblem  $problem  What stopped it or held part of it over; null for nothing.
     */
    public function __construct(
        public CarbonImmutable $syncedAt,
        public ?DirectorySyncProblem $problem,
    ) {}
}
