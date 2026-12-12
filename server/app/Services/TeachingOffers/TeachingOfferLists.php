<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Resources\TeachingOffers\TeachingOfferList;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The pages of offers to teach the two lists answer (docs/design.md EVT-18): a person's, and everyone's,
 * with the course or the class a filter names found by its id, one named by nothing on record listing
 * nothing.
 */
final readonly class TeachingOfferLists
{
    /**
     * @param  TeachingOfferReader  $reader  The offers.
     * @param  TeachingOfferResources  $resources  The answer for each.
     * @param  Courses  $courses  The course a filter names.
     */
    public function __construct(
        private TeachingOfferReader $reader,
        private TeachingOfferResources $resources,
        private Courses $courses,
    ) {}

    /**
     * One page.
     *
     * @param  ?Person  $person  The person whose offers are listed; null for everyone's.
     * @param  ?string  $courseId  Only offers for this course or a class of it; null for any.
     * @param  ?string  $eventId  Only offers naming this class; null for any.
     * @param  ?TeachingOfferStatus  $status  Only offers of this status; null for any.
     * @param  PageRequest  $request  The page.
     * @return TeachingOfferList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?string $courseId, ?string $eventId, ?TeachingOfferStatus $status, PageRequest $request): TeachingOfferList|Refusal
    {
        $page = $this->reader->page(
            $person,
            $courseId === null ? null : ($this->courses->record($courseId)->id ?? 0),
            $eventId === null ? null : ((int) Event::query()->where('public_id', $eventId)->value('id')),
            $status,
            $request,
        );
        if ($page instanceof Refusal) {
            return $page;
        }

        return new TeachingOfferList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
