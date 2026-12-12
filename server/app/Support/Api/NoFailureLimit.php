<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Support\RateLimits\PendingFailure;
use Illuminate\Http\Request;

/**
 * The failure limit until the rate limits part binds its own: nothing is counted, as no class counts
 * anything until that part defines its limiters.
 */
final readonly class NoFailureLimit implements FailureLimit
{
    /**
     * Count nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  Request  $request  The call.
     */
    #[\Override]
    public function countFailure(RateLimitClass $class, Request $request): void {}

    /**
     * Settle nothing: nothing was counted.
     *
     * @param  PendingFailure  $pending  The failure.
     * @param  bool  $failed  Whether the call failed.
     */
    #[\Override]
    public function settleFailure(PendingFailure $pending, bool $failed): void {}

    /**
     * Count nothing, and leave the credential's own refusal as the answer.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countRefusedCredential(RateLimitClass $class, string $callerAddress): ?RefusalResponse
    {
        return null;
    }

    /**
     * Record nothing.
     *
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function recordRefusedCredential(string $callerAddress): void {}

    /**
     * No address is past a number.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function checkOverLimit(RateLimitClass $class, string $callerAddress): ?RefusalResponse
    {
        return null;
    }

    /**
     * Count nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function countUnproven(RateLimitClass $class, string $callerAddress): void {}

    /**
     * Take back nothing.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $callerAddress  The caller's address.
     */
    #[\Override]
    public function decrementUnproven(RateLimitClass $class, string $callerAddress): void {}
}
