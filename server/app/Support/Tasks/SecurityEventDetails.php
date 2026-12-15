<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;

/**
 * What a task of the security events task list is about (docs/design.md SEC-28, QUE-2): the type of the
 * counts folded into it, the limit's class and what it counts where the counts are of a limit, what they
 * were counted against, and how many of them the task holds now. Computed when the task is read.
 */
final readonly class SecurityEventDetails
{
    /**
     * @param  SecurityEventType  $type  The type of the counts.
     * @param  ?RateLimitClass  $rateLimitClass  The limit's class, for counts of a limit; null otherwise.
     * @param  ?CountedBy  $countedBy  What the limit counts, for counts of a limit; null otherwise.
     * @param  string  $subject  What the counts are against: an address (an IPv6 one by its /64), a person,
     *                           a key or a target, as the counts name it.
     * @param  int  $count  How many sessions the task's counts hold together.
     */
    public function __construct(
        public SecurityEventType $type,
        public ?RateLimitClass $rateLimitClass,
        public ?CountedBy $countedBy,
        public string $subject,
        public int $count,
    ) {}
}
