<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Support\Contract\Example;

/**
 * The caller's own person as an instructor of a program (CERT-11, EVT-41): they are on its
 * list of instructors, and whether they are active for it.
 */
#[Example(['active' => true])]
final readonly class ProgramYoursInstructor
{
    /**
     * @param  bool  $active  Whether they are active for the program, and so told when it or a session of it needs a teacher.
     */
    public function __construct(
        public bool $active,
    ) {}
}
