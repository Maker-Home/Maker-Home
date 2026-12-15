<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Contracts\Sessions\ProgramInstructorList;

/**
 * A record reached by the people on the list of instructors of the program it is (docs/design.md EVT-11,
 * CERT-11, PRM-15): a program. Who is on the list is the programs part's to say ({@see ProgramInstructorList}),
 * read each time it is asked, so a person taken off the list, or whose holding has ended, reaches it no
 * more at once. The permission function answers the relationship `programInstructor` for a caller on it,
 * with their roles' powers live.
 */
interface InstructedProgramRecord
{
    /**
     * The row key of the program the record is.
     */
    public function instructedProgramKey(): int;
}
