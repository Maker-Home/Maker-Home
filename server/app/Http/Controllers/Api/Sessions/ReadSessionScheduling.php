<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Resources\Sessions\SchedulableProgram;
use App\Http\Resources\Sessions\SessionSchedulingOptions;
use App\Models\People\Person;
use App\Services\Sessions\SessionScheduling;
use App\Support\Sessions\ProgramDetails;

/**
 * Read what the form that schedules a session needs, in one read (docs/design.md EVT-11, POR-12, EVT-25): the
 * programs the person is an instructor of and may schedule, not retired, each with its id, its name and
 * its length where it states one, and the areas a session may be held in, not retired.
 * A person on no program's list is given neither. A person reads their own alone: another person's id is
 * answered as an id that names nobody (R129).
 */
final readonly class ReadSessionScheduling
{
    /**
     * @param  SessionScheduling  $scheduling  The programs and the areas.
     */
    public function __construct(private SessionScheduling $scheduling) {}

    /**
     * What the form needs.
     *
     * @param  Person  $personId  The person the path named, the caller.
     */
    public function __invoke(Person $personId): SessionSchedulingOptions
    {
        $programs = $this->scheduling->programsOf($personId);

        return new SessionSchedulingOptions(
            array_map(static fn (ProgramDetails $program): SchedulableProgram => SchedulableProgram::of($program), $programs),
            $this->scheduling->areasFor($programs),
        );
    }
}
