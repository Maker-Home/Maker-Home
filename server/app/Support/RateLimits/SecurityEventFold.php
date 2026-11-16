<?php

declare(strict_types=1);

namespace App\Support\RateLimits;

use App\Enums\RateLimits\SecurityEventType;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * One fold of the security events (docs/design.md SEC-28, QUE-2): the counts of one type, class, what is
 * counted and subject since a quiet spell, which the security events queue holds as one item while its
 * newest count is recent, named by the stored id of its first count. It says what a person blocks or
 * revokes: the subject, and how often and over what time it was counted.
 */
final readonly class SecurityEventFold
{
    /**
     * @param  PublicId  $id  The item's id: the stored id of the fold's first count.
     * @param  SecurityEventType  $type  What was refused.
     * @param  ?string  $rateLimitClass  The limit's class, for a limit.
     * @param  ?string  $countedBy  What the limit counts, for a limit.
     * @param  string  $subject  What the counts are against: an address, the caller as the log names it, or
     *                           a few words naming a target.
     * @param  int  $count  The counts of the fold added up.
     * @param  CarbonImmutable  $since  When its first count was counted.
     * @param  CarbonImmutable  $last  When its newest count was counted.
     */
    public function __construct(
        public PublicId $id,
        public SecurityEventType $type,
        public ?string $rateLimitClass,
        public ?string $countedBy,
        public string $subject,
        public int $count,
        public CarbonImmutable $since,
        public CarbonImmutable $last,
    ) {}
}
