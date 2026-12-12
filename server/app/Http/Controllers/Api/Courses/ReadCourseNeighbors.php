<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\People\PersonRepository;
use App\Http\Requests\Courses\ReadCourseNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Courses\Course;
use App\Services\Courses\CourseListVisibility;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Read where a course stands in the list of courses (docs/design.md ADM-1, R526): the courses before and
 * after it under the list's own search, filters and order, as listing the courses gives them to the
 * caller, its place and the total, so that a course's page can step through the list it was opened from.
 * Each neighbor is named by its name. The list is worked out afresh and nothing is kept. It is read as the
 * list is: a caller who holds the permission for every course steps through them all, anyone else through
 * the courses they can come to, and a filter the list refuses the caller is refused here the same way and
 * counted the same. A course the list no longer keeps keeps its place by its own values of the order; an
 * instructor's id that names nobody lists nothing.
 */
final readonly class ReadCourseNeighbors
{
    /**
     * @param  Courses  $courses  The list.
     * @param  CourseListVisibility  $visibility  Which filters the caller may use, and which courses the list shows them.
     * @param  PersonRepository  $people  The person a list is filtered by.
     * @param  EventCategoryRepository  $categories  The category a list is filtered by.
     */
    public function __construct(
        private Courses $courses,
        private CourseListVisibility $visibility,
        private PersonRepository $people,
        private EventCategoryRepository $categories,
    ) {}

    /**
     * The course's place.
     *
     * @param  ReadCourseNeighborsRequest  $request  The list's search, filters and order.
     * @param  Course|CourseForAudience  $courseId  The course the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a filter on demand from a
     *                               caller who does not read the demand for every course, or for a person
     *                               other than the caller's own from one who does not see the instructors
     *                               of every course; or `secondFactorNeeded` where only their roles would
     *                               let them and those powers are not live.
     */
    public function __invoke(ReadCourseNeighborsRequest $request, Course|CourseForAudience $courseId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $needsTeacher = $request->needsTeacher();
        $notMeetingDemand = $request->notMeetingDemand();
        $instructorId = $request->instructorId();
        $refused = $this->visibility->refusedFilter($caller, $needsTeacher !== null || $notMeetingDemand !== null, $instructorId);
        if ($refused !== null) {
            return $refused;
        }
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        $categoryId = $request->categoryId();
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        if (($instructorId !== null && $instructor === null) || ($categoryId !== null && $category === null)) {
            return ListNeighbors::of(Neighbors::none());
        }
        $neighbors = $this->courses->neighbors(CourseForAudience::courseOf($courseId), $this->visibility->audiencesOf($caller), $request->scheduled(), $needsTeacher, $notMeetingDemand,
            $request->needsMoreInstructors(), $instructor?->id, $request->words(), $request->sort(), $request->retired(), $category?->key);

        return ListNeighbors::of($neighbors->map(static fn (Course $course): ListNeighbor => new ListNeighbor($course->publicId(), $course->name)));
    }
}
