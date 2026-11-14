<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RateLimits;

use App\Http\Resources\RateLimits\SecurityEvent;
use App\Support\RateLimits\SecurityEventFold;

/**
 * Read one item of the security events queue (docs/design.md SEC-28, QUE-2): the kind, the limit's class
 * and what it counts, the subject, how many times and from when to when, read from the counts as they are
 * folded now. It is what a person opens from the item to block an address or revoke a key, and it stays
 * readable after the source has paused.
 */
final readonly class ReadSecurityEvent
{
    /**
     * Read it.
     *
     * @param  SecurityEventFold  $securityEventId  The item the path named.
     */
    public function __invoke(SecurityEventFold $securityEventId): SecurityEvent
    {
        return SecurityEvent::of($securityEventId);
    }
}
