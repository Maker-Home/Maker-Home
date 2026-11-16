<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Enums\Activity\ActivityType;

/**
 * One page of a person's activity (docs/design.md ADM-2, R525, API-5): the lines, newest first and at one
 * moment in the order of the types, the cursor of the next page, the types this caller is offered and the
 * types of this page that were held back for want of a reauthentication.
 */
final readonly class ActivityPage
{
    /**
     * @param  list<ActivityEntry>  $entries  The lines, in the list's order.
     * @param  ?string  $nextCursor  The sealed point of the last line given; null on the last page.
     * @param  list<ActivityType>  $offered  Every type whose permission the caller holds for the person
     *                                       and that some part gives, in the order of the types.
     * @param  list<ActivityType>  $waitingOnReauthentication  The types asked for that were held back because the
     *                                                         caller has not given a recent reauthentication.
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
        public array $offered,
        public array $waitingOnReauthentication,
    ) {}
}
