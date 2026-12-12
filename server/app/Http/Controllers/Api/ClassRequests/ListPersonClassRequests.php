<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Http\Requests\ClassRequests\ListClassRequestsRequest;
use App\Http\Resources\ClassRequests\ClassRequestList;
use App\Models\People\Person;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\ClassRequests\ClassRequestResources;
use App\Services\Courses\Courses;
use App\Support\Refusal;

/**
 * List a person's class requests (docs/design.md EVT-17), newest first: the portal's list of the
 * person's own requests, and a person's page for an admin who runs events.
 */
final readonly class ListPersonClassRequests
{
    /**
     * @param  ClassRequestReader  $reader  The requests.
     * @param  ClassRequestResources  $resources  The answer for each.
     * @param  Courses  $courses  The course a filter names.
     */
    public function __construct(
        private ClassRequestReader $reader,
        private ClassRequestResources $resources,
        private Courses $courses,
    ) {}

    /**
     * One page of the person's requests.
     *
     * @param  ListClassRequestsRequest  $request  The filters and the page.
     * @param  Person  $personId  The person the path names.
     * @return ClassRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListClassRequestsRequest $request, Person $personId): ClassRequestList|Refusal
    {
        $courseId = $request->courseId();
        $page = $this->reader->page($personId, $courseId === null ? null : ($this->courses->record($courseId)->id ?? 0), $request->status(), $request->suggestion(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ClassRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
