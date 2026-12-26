<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Contract\Example;
use App\Support\Tasks\SecurityEventDetails;

/**
 * What a task of the security events task list holds, as the API gives it (SEC-28, QUE-2,
 * W-62): the type of its counts, the limit's class and what it counts for counts of a limit, how many
 * events it holds, and what they were counted against, which is given only to a caller who may see what
 * is limited.
 */
#[Example(['type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'count' => 57, 'subject' => '203.0.113.7'])]
final readonly class TaskSecurityEvent
{
    /**
     * @param  SecurityEventType  $type  The type of the counts.
     * @param  ?RateLimitClass  $rateLimitClass  The limit's class, for counts of a limit; null otherwise.
     * @param  ?CountedBy  $countedBy  What the limit counts, for counts of a limit; null otherwise.
     * @param  int  $count  How many events the task holds.
     * @param  ?string  $subject  What they were counted against: an address (an IPv6 one by its /64), or
     *                            the id of the person, token or key, or a few words naming the target;
     *                            null when the caller may not see what is limited.
     */
    public function __construct(
        public SecurityEventType $type,
        public ?RateLimitClass $rateLimitClass,
        public ?CountedBy $countedBy,
        public int $count,
        public ?string $subject,
    ) {}

    /**
     * The answer for a task's counts.
     *
     * @param  SecurityEventDetails  $facts  The counts.
     * @param  bool  $subjectShown  Whether the caller may see what they were counted against.
     */
    public static function of(SecurityEventDetails $facts, bool $subjectShown): self
    {
        return new self($facts->type, $facts->rateLimitClass, $facts->countedBy, $facts->count, $subjectShown ? $facts->subject : null);
    }
}
