<?php

declare(strict_types=1);

namespace App\Support\InstructorApplications;

use App\Http\Resources\InstructorApplications\InstructorApplication;

/**
 * A program as the caller's own person may apply to teach it (docs/design.md EVT-41): their open
 * instructor application for it, and whether applying now would be taken.
 */
final readonly class ProgramApplying
{
    /**
     * @param  ?InstructorApplication  $application  Their open application for the program, as its operations give one; null for none.
     * @param  bool  $mayApply  Whether applying to teach the program for themselves now would be taken.
     */
    public function __construct(
        public ?InstructorApplication $application,
        public bool $mayApply,
    ) {}
}
