<?php

declare(strict_types=1);

namespace App\Support\Channels;

use App\Enums\Channels\AutomaticChannelProblem;
use Carbon\CarbonImmutable;

/**
 * How an automatic channel's last run finished (docs/design.md SLK-4): when, and what stopped it.
 */
final readonly class ChannelSync
{
    /**
     * @param  CarbonImmutable  $syncedAt  When it finished, in UTC.
     * @param  ?AutomaticChannelProblem  $problem  What stopped it or held part of it over; null for nothing.
     */
    public function __construct(
        public CarbonImmutable $syncedAt,
        public ?AutomaticChannelProblem $problem,
    ) {}
}
