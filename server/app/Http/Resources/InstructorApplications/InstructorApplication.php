<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * An instructor application, as the API gives it (docs/design.md EVT-41): the person who asks to be
 * evaluated to teach a course, the course, what they know of it, where it stands, and when it was made
 * and ended. Its status is worked out from how it ended.
 */
final readonly class InstructorApplication
{
    /**
     * @param  PublicId  $id  The application's id.
     * @param  ?PersonSummary  $person  The person who applied; left out to a caller who may not see their name.
     * @param  CourseSummary  $course  The course.
     * @param  string  $note  What they know of the course, in their own words.
     * @param  InstructorApplicationStatus  $status  Open, or how it ended.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it is open.
     */
    public function __construct(
        public PublicId $id,
        #[MayBeLeftOut] public ?PersonSummary $person,
        public CourseSummary $course,
        public string $note,
        public InstructorApplicationStatus $status,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
    ) {}
}
