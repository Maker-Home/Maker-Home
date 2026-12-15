<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Contracts\Permissions\AudienceRecord;
use App\Contracts\Permissions\InstructedProgramRecord;
use App\Models\Programs\Program;
use App\Services\Programs\ProgramPathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A program that is offered, as a path names it (docs/design.md EVT-17, EVT-1, EVT-2): a record for the
 * people who can come to it, which the permission function reaches through `audience` for a caller among
 * them, by the key `events.program.view`. A program for everyone is for every person signed in, and a
 * program for members for the members, the one set the sessions for members are for. A retired program is
 * named by its plain record instead ({@see ProgramPathResolver}), which no relationship reaches.
 */
final readonly class ProgramForAudience implements AudienceRecord, InstructedProgramRecord
{
    /**
     * @param  Program  $program  The program, not retired.
     */
    public function __construct(public Program $program) {}

    /**
     * The people the program is for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return (new ProgramsFor($this->program->audience))->audience();
    }

    /**
     * The program itself, whose list of instructors schedules its classes (EVT-11).
     */
    #[\Override]
    public function instructedProgramKey(): int
    {
        return $this->program->id;
    }

    /**
     * The program, whichever way a path named it.
     *
     * @param  Program|self  $named  What the path's `programId` was resolved to.
     */
    public static function programOf(Program|self $named): Program
    {
        return $named instanceof self ? $named->program : $named;
    }
}
