<?php

declare(strict_types=1);

namespace App\Support\InstructorApplications;

use App\Http\Resources\InstructorApplications\InstructorApplication;

/**
 * A course as the caller's own person may apply to teach it (docs/design.md EVT-41): their open
 * instructor application for it, and whether applying now would be taken.
 */
final readonly class CourseApplying
{
    /**
     * @param  ?InstructorApplication  $application  Their open application for the course, as its operations give one; null for none.
     * @param  bool  $mayApply  Whether applying to teach the course for themselves now would be taken.
     */
    public function __construct(
        public ?InstructorApplication $application,
        public bool $mayApply,
    ) {}
}
