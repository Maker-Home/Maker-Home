<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Http\Resources\ClassRequests\ClassRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;

/**
 * What a course is to the caller's own person (docs/design.md EVT-17, POR-8): their open request for it,
 * whether asking for it would be taken now and, where not, what keeps them from it, worked out by the one
 * decision asking itself is taken by, so a screen never offers what asking then refuses; whether they
 * are on its list of instructors, and active for it (CERT-11); and their open instructor application for
 * it, and whether applying to teach it would be taken now, worked out by the one decision applying itself
 * is taken by (EVT-41).
 */
final readonly class CourseYours
{
    /**
     * @param  ?ClassRequest  $classRequest  Their open request for the course, as the operations of class requests give one; null for none.
     * @param  bool  $mayRequest  Whether asking for the course for themselves now would be taken.
     * @param  ?CourseMissing  $missing  What keeps them from asking now; null where they may.
     * @param  ?CourseYoursInstructor  $instructor  Them as an instructor of the course; null where they are not on its list of instructors.
     * @param  ?InstructorApplication  $instructorApplication  Their open application to teach the course, as the operations of instructor applications give one; null for none.
     * @param  bool  $mayApply  Whether applying to teach the course for themselves now would be taken.
     */
    public function __construct(
        public ?ClassRequest $classRequest,
        public bool $mayRequest,
        public ?CourseMissing $missing,
        public ?CourseYoursInstructor $instructor,
        public ?InstructorApplication $instructorApplication,
        public bool $mayApply,
    ) {}
}
