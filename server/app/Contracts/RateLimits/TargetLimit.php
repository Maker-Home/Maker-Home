<?php

declare(strict_types=1);

namespace App\Contracts\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\RateLimitTarget;

/**
 * The limit by target of an operation (docs/design.md SEC-7, SEC-10, SEC-63, API-10, R47): the count of
 * what a call is aimed at, kept apart from the count of its source.
 *
 * The API layer asks it in a step of its own, once the caller is known to be allowed and the records the
 * path names are known to be theirs, and before the input is checked, so a call refused for its
 * credential, its permission or its record moves no target's count, and nobody who may not make the call
 * can hold a target over its number. The rate limits part binds it; until that part is there, nothing is
 * counted.
 */
interface TargetLimit
{
    /**
     * Count one call against its target.
     *
     * @param  RateLimitClass  $class  The operation's rate limit class, which counts targets.
     * @param  RateLimitTarget  $target  What the call is aimed at.
     * @return ?RefusalResponse The refusal `overLimit`, with `Retry-After`, when the target is over its
     *                          number, the call not counted; null once it is counted and may go.
     *
     * @throws \LogicException When the class counts no target.
     */
    public function limitTarget(RateLimitClass $class, RateLimitTarget $target): ?RefusalResponse;
}
