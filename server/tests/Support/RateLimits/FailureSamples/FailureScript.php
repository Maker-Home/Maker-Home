<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits\FailureSamples;

use App\Support\Api\FailedResponse;
use App\Support\Refusal;

/**
 * What the failure sample answers its next calls: a refusal, something thrown, or a success, marked as a
 * failure or not; and how many times its own code ran.
 */
final class FailureScript
{
    /** The answer of every call until it is changed: a refusal, a throwable to throw, or null for a success. */
    public Refusal|\Throwable|null $result = null;

    /** @var ?\Closure(): void What the operation does first, before it answers; null for nothing. */
    public ?\Closure $first = null;

    /** Whether the operation marks its answer as a failure ({@see FailedResponse}). */
    public bool $mark = false;

    /** How many times the operation's own code ran. */
    public int $runs = 0;
}
