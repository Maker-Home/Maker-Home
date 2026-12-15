<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * What the form that schedules a session needs, in one read (docs/design.md EVT-11, POR-12, EVT-25): the
 * programs the person is an instructor of and may schedule, and the areas a session may be held in. A person
 * on no program's list is given neither.
 */
final readonly class SessionSchedulingOptions
{
    /**
     * @param  list<SchedulableProgram>  $programs  The programs the person is on the list of instructors of, not retired, by name; empty for none.
     * @param  list<Reference>  $areas  The areas a session may be held in, not retired, by name; empty where there is no program.
     */
    public function __construct(
        public array $programs,
        #[References('area')] public array $areas,
    ) {}
}
