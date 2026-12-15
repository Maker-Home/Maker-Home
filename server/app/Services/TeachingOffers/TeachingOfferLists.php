<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Resources\TeachingOffers\TeachingOfferList;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The pages of offers to teach the two lists answer (docs/design.md EVT-18): a person's, and everyone's,
 * with the program or the class a filter names found by its id, one named by nothing on record listing
 * nothing.
 */
final readonly class TeachingOfferLists
{
    /**
     * @param  TeachingOfferReader  $reader  The offers.
     * @param  TeachingOfferResources  $resources  The answer for each.
     * @param  Programs  $programs  The program a filter names.
     */
    public function __construct(
        private TeachingOfferReader $reader,
        private TeachingOfferResources $resources,
        private Programs $programs,
    ) {}

    /**
     * One page.
     *
     * @param  ?Person  $person  The person whose offers are listed; null for everyone's.
     * @param  ?string  $programId  Only offers for this program or a session of it; null for any.
     * @param  ?string  $sessionId  Only offers naming this class; null for any.
     * @param  ?TeachingOfferStatus  $status  Only offers of this status; null for any.
     * @param  PageRequest  $request  The page.
     * @return TeachingOfferList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?string $programId, ?string $sessionId, ?TeachingOfferStatus $status, PageRequest $request): TeachingOfferList|Refusal
    {
        $page = $this->reader->page(
            $person,
            $programId === null ? null : ($this->programs->record($programId)->id ?? 0),
            $sessionId === null ? null : ((int) Session::query()->where('public_id', $sessionId)->value('id')),
            $status,
            $request,
        );
        if ($page instanceof Refusal) {
            return $page;
        }

        return new TeachingOfferList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
