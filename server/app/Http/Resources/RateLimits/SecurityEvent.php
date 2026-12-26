<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\RateLimits\SecurityEventFold;

/**
 * One item of the security events list as a person reads it to act (SEC-28, SEC-7): what
 * was refused, against what, how often, and from when to when, so the address or the caller can be
 * blocked once the source has paused.
 */
#[Example(['id' => 'Hn6bT2sW', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '203.0.113.7', 'count' => 57, 'firstCountedAt' => '2030-05-04T02:10:00Z', 'lastCountedAt' => '2030-05-04T02:40:00Z'])]
final readonly class SecurityEvent
{
    /**
     * @param  string  $id  The event's id, as the security events list names its task.
     * @param  SecurityEventType  $type  What was refused.
     * @param  ?string  $rateLimitClass  A key of the rate limit class catalogue, for a limit; null otherwise.
     * @param  ?CountedBy  $countedBy  What the limit counts, for a limit; null otherwise.
     * @param  string  $subject  What the counts are against: an address (an IPv6 one as its /64), the
     *                           caller as the log names it, or a few words naming the target. An email
     *                           address is never shown: it is named by a fingerprint kept under a key of
     *                           the server's own, which no list of addresses can be checked against.
     * @param  int  $count  How many times it was counted, in all. Derived.
     * @param  \DateTimeInterface  $firstCountedAt  When it was first counted.
     * @param  \DateTimeInterface  $lastCountedAt  When it was last counted. Derived.
     */
    public function __construct(
        public string $id,
        public SecurityEventType $type,
        public ?string $rateLimitClass,
        public ?CountedBy $countedBy,
        public string $subject,
        #[Derived] public int $count,
        public \DateTimeInterface $firstCountedAt,
        #[Derived] public \DateTimeInterface $lastCountedAt,
    ) {}

    /**
     * The answer of one fold.
     *
     * @param  SecurityEventFold  $fold  The fold.
     */
    public static function of(SecurityEventFold $fold): self
    {
        return new self(
            $fold->id->value,
            $fold->type,
            $fold->rateLimitClass,
            $fold->countedBy === null ? null : CountedBy::tryFrom($fold->countedBy),
            $fold->subject,
            $fold->count,
            $fold->since,
            $fold->last,
        );
    }
}
