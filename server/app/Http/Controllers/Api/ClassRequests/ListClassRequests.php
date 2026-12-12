<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ClassRequests\ListClassRequestsRequest;
use App\Http\Resources\ClassRequests\ClassRequestList;
use App\Services\ClassRequests\ClassRequestAuthorization;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\ClassRequests\ClassRequestResources;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List every class request (docs/design.md EVT-17), newest first: the admins' list of requests and
 * suggestions, for those who run events. A steward whose holding is limited to an area is given the
 * suggestions that name an area under it, and nothing else (PRM-5). A course named by no course on record
 * lists nothing.
 */
final readonly class ListClassRequests
{
    /**
     * @param  ClassRequestReader  $reader  The requests.
     * @param  ClassRequestResources  $resources  The answer for each.
     * @param  Courses  $courses  The course a filter names.
     * @param  ClassRequestAuthorization  $authorization  What a limited caller reaches.
     */
    public function __construct(
        private ClassRequestReader $reader,
        private ClassRequestResources $resources,
        private Courses $courses,
        private ClassRequestAuthorization $authorization,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListClassRequestsRequest  $request  The filters and the page.
     * @return ClassRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListClassRequestsRequest $request): ClassRequestList|Refusal
    {
        $courseId = $request->courseId();
        $page = $this->reader->page(null, $courseId === null ? null : ($this->courses->record($courseId)->id ?? 0), $request->status(), $request->suggestion(), $request->page(), $this->authorization->areaKeys(Caller::of($request), Permission::EventsClassRequestView));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClassRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
