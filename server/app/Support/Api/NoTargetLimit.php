<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\RateLimits\RateLimitTarget;

/**
 * The limit by target until the rate limits part binds its own: nothing is counted, as no class counts
 * anything until that part defines its limiters.
 */
final readonly class NoTargetLimit implements TargetLimit
{
    /**
     * Count nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  RateLimitTarget  $target  The target.
     */
    #[\Override]
    public function limitTarget(RateLimitClass $class, RateLimitTarget $target): ?RefusalResponse
    {
        return null;
    }
}
