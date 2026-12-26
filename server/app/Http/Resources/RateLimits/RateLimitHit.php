<?php

declare(strict_types=1);

namespace App\Http\Resources\RateLimits;

use App\Enums\Catalogue\CountedBy;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * One source or target that is over a limit now (SEC-7).
 */
#[Example(['rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '203.0.113.7', 'limitedSince' => '2030-05-04T18:30:00Z', 'waitSeconds' => 42])]
final readonly class RateLimitHit
{
    /**
     * @param  string  $rateLimitClass  A key of the rate limit class catalogue.
     * @param  CountedBy  $countedBy  What the limit counts.
     * @param  string  $subject  What is limited: an address (an IPv6 one as its /64), or the id of the
     *                           person, token or key, or a few words naming the target.
     * @param  \DateTimeInterface  $limitedSince  When it first went over the limit in this wait.
     * @param  int  $waitSeconds  The seconds until it may call again, from 0. Derived.
     */
    public function __construct(
        public string $rateLimitClass,
        public CountedBy $countedBy,
        public string $subject,
        public \DateTimeInterface $limitedSince,
        #[Derived] public int $waitSeconds,
    ) {}
}
