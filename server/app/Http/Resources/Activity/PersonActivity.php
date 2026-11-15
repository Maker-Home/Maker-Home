<?php

declare(strict_types=1);

namespace App\Http\Resources\Activity;

use App\Enums\Activity\ActivityKind;
use App\Support\Activity\ActivityPage;

/**
 * One page of a person's activity, newest first (docs/design.md ADM-2, R525, API-5), with the kinds the
 * caller is offered and the kinds held back for want of a proof.
 */
final readonly class PersonActivity
{
    /**
     * @param  list<PersonActivityLine>  $items  The lines, newest first; lines at one moment in the order of their kinds.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  list<ActivityKind>  $offeredKinds  Every kind the caller may be shown for this person, in the order of the kinds: the kinds a client offers to narrow the list to. A kind waiting on a proof is among them.
     * @param  list<ActivityKind>  $waitingOnProof  The kinds asked for whose lines were held back because the caller has not confirmed it is them lately. Once a recent proof is given, the same call shows them.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public array $offeredKinds,
        public array $waitingOnProof,
    ) {}

    /**
     * The answer for a page.
     *
     * @param  ActivityPage  $page  The page.
     */
    public static function of(ActivityPage $page): self
    {
        return new self(
            array_map(PersonActivityLine::of(...), $page->entries),
            $page->nextCursor,
            $page->offered,
            $page->waitingOnProof,
        );
    }
}
