<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Enums\Activity\ActivityKind;

/**
 * One page of a person's activity (docs/design.md ADM-2, R525, API-5): the lines, newest first and at one
 * moment in the order of the kinds, the cursor of the next page, the kinds this caller is offered and the
 * kinds of this page that were held back for want of a proof.
 */
final readonly class ActivityPage
{
    /**
     * @param  list<ActivityEntry>  $entries  The lines, in the list's order.
     * @param  ?string  $nextCursor  The sealed point of the last line given; null on the last page.
     * @param  list<ActivityKind>  $offered  Every kind whose permission the caller holds for the person
     *                                       and that some part gives, in the order of the kinds.
     * @param  list<ActivityKind>  $waitingOnProof  The kinds asked for that were held back because the
     *                                              caller has not given a recent proof.
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
        public array $offered,
        public array $waitingOnProof,
    ) {}
}
