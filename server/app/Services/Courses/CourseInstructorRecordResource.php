<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Courses\ListCourseInstructors;
use App\Http\Resources\Courses\CourseInstructor;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Courses\CourseForAudience;

/**
 * A person on a course's list of instructors as that list gives them to the caller, their row there, built
 * again under the course's lock, for the check of a write's `If-Match` (docs/design.md API-26, EVT-17). A line
 * of the list has no read of one and is named by the course and the person together, so it is registered
 * under its type, `courseInstructor`. The course's row is locked, as a change of the line locks it. Nothing is
 * answered to a caller the list would not give the line: one without the permission the list declares for
 * the course, or one who may not see the person's name, nor for a person not on the list.
 */
final readonly class CourseInstructorRecordResource implements PathRecordResource
{
    /** The name a line of a course's instructors is registered under, the record's type. */
    public const string NAME = 'courseInstructor';

    /**
     * @param  CourseInstructors  $instructors  Who is on the list, and who is active.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the course.
     */
    public function __construct(
        private CourseInstructors $instructors,
        private PersonMentions $mentions,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the course the path names, and answer the person's line as the list would; nothing where the list
     * would not give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records: the course and the person.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?CourseInstructor
    {
        $named = $path->records[CourseRecordResource::PARAMETER] ?? null;
        $person = $path->records['personId'] ?? null;
        if ((! $named instanceof Course && ! $named instanceof CourseForAudience) || ! $person instanceof Person || ! $this->reads->isGrantedFor($caller, ListCourseInstructors::class, $named)) {
            return null;
        }
        $locked = Course::query()->whereKey(CourseForAudience::courseOf($named)->id)->lockForUpdate()->first();
        if ($locked === null || ! $this->instructors->lists($locked, $person) || $this->mentions->givenAmong([$person], $caller) === []) {
            return null;
        }

        return CourseInstructor::of($person, $this->instructors->activeOf($locked, [$person]) !== []);
    }
}
