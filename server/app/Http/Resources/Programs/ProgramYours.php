<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Http\Resources\SessionRequests\SessionRequest;
use App\Support\Contract\Example;

/**
 * What a program is to the caller's own person (EVT-17, POR-8): their open request for it,
 * whether asking for it would be taken now and, where not, what keeps them from it, worked out by the one
 * decision asking itself is taken by, so a screen never offers what asking then refuses; whether they
 * are on its list of instructors, and active for it (CERT-11); and their open instructor application for
 * it, and whether applying to teach it would be taken now, worked out by the one decision applying itself
 * is taken by (EVT-41).
 */
#[Example(['mayRequest' => true, 'mayApply' => true])]
final readonly class ProgramYours
{
    /**
     * @param  ?SessionRequest  $sessionRequest  Their open request for the program, as the operations of session requests give one; null for none.
     * @param  bool  $mayRequest  Whether asking for the program for themselves now would be taken.
     * @param  ?ProgramMissing  $missing  What keeps them from asking now; null where they may.
     * @param  ?ProgramYoursInstructor  $instructor  Them as an instructor of the program; null where they are not on its list of instructors.
     * @param  ?InstructorApplication  $instructorApplication  Their open application to teach the program, as the operations of instructor applications give one; null for none.
     * @param  bool  $mayApply  Whether applying to teach the program for themselves now would be taken.
     */
    public function __construct(
        public ?SessionRequest $sessionRequest,
        public bool $mayRequest,
        public ?ProgramMissing $missing,
        public ?ProgramYoursInstructor $instructor,
        public ?InstructorApplication $instructorApplication,
        public bool $mayApply,
    ) {}
}
