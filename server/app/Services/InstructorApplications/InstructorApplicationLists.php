<?php

declare(strict_types=1);

namespace App\Services\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Resources\InstructorApplications\InstructorApplicationList;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * The pages of instructor applications the two lists answer (docs/design.md EVT-41): a person's, and
 * everyone's, with the course a filter names found by its id, one named by nothing on record listing
 * nothing.
 */
final readonly class InstructorApplicationLists
{
    /**
     * @param  InstructorApplicationReader  $reader  The applications.
     * @param  InstructorApplicationResources  $resources  The answer for each.
     * @param  Courses  $courses  The course a filter names.
     */
    public function __construct(
        private InstructorApplicationReader $reader,
        private InstructorApplicationResources $resources,
        private Courses $courses,
    ) {}

    /**
     * One page.
     *
     * @param  ?Person  $person  The person whose applications are listed; null for everyone's.
     * @param  ?string  $courseId  Only applications for this course; null for any.
     * @param  ?InstructorApplicationStatus  $status  Only applications of this status; null for any.
     * @param  PageRequest  $request  The page.
     * @return InstructorApplicationList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?string $courseId, ?InstructorApplicationStatus $status, PageRequest $request): InstructorApplicationList|Refusal
    {
        $page = $this->reader->page($person, $courseId === null ? null : ($this->courses->record($courseId)->id ?? 0), $status, $request);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new InstructorApplicationList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
