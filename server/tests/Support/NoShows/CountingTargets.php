<?php

declare(strict_types=1);

namespace Tests\Support\NoShows;

use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitTarget;

/**
 * A limit by target that refuses nothing and keeps the subject of each target it is asked of.
 */
final class CountingTargets implements TargetLimit
{
    /** @var list<string> The subjects asked of, in order. */
    public array $subjects = [];

    /**
     * Keep the target.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  RateLimitTarget  $target  The target.
     */
    #[\Override]
    public function countTarget(RateLimitClass $class, RateLimitTarget $target): ?RefusalResponse
    {
        $this->subjects[] = $target->subject;

        return null;
    }
}
