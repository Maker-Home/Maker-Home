<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Http\Resources\RateLimits\SecurityEvent;
use App\Support\RateLimits\SecurityEventFold;

/**
 * Read one task of the security events list (SEC-28, QUE-2): the type, the limit's class
 * and what it counts, the subject, how many times and from when to when, read from the counts as they are
 * folded now. It stays readable after the source has paused.
 */
final readonly class ReadSecurityEvent
{
    /** Read it. */
    public function __invoke(SecurityEventFold $securityEventId): SecurityEvent
    {
        return SecurityEvent::of($securityEventId);
    }
}
