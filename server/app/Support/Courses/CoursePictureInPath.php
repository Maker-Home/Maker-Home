<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Contracts\Permissions\AudienceRecord;
use App\Contracts\Permissions\InstructedCourseRecord;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Services\Courses\CoursePicturePathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A course's picture as a path names it, under its course (docs/design.md EVT-1, EVT-38, SEC-10): reached
 * as its course is, by the course's audience and by its list of instructors, so a reader of the course
 * reads its picture ({@see CoursePicturePathResolver}). The course comes before it in every path and is
 * asked about first, so a retired course's picture is reached only by whoever reads every course.
 */
final readonly class CoursePictureInPath implements AudienceRecord, InstructedCourseRecord
{
    /**
     * @param  CoursePicture  $picture  The picture.
     * @param  Course  $course  Its course.
     */
    public function __construct(
        public CoursePicture $picture,
        public Course $course,
    ) {}

    /**
     * The people its course is for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return (new CoursesFor($this->course->audience))->audience();
    }

    /**
     * Its course, whose list of instructors changes it.
     */
    #[\Override]
    public function instructedCourseKey(): int
    {
        return $this->course->id;
    }
}
