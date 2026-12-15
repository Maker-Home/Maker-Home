<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Contracts\Permissions\AudienceRecord;
use App\Contracts\Permissions\InstructedProgramRecord;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramPicture;
use App\Services\Programs\ProgramPicturePathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A program's picture as a path names it, under its program (docs/design.md EVT-1, EVT-38, SEC-10): reached
 * as its program is, by the program's audience and by its list of instructors, so a reader of the program
 * reads its picture ({@see ProgramPicturePathResolver}). The program comes before it in every path and is
 * asked about first, so a retired program's picture is reached only by whoever reads every program.
 */
final readonly class ProgramPictureInPath implements AudienceRecord, InstructedProgramRecord
{
    /**
     * @param  ProgramPicture  $picture  The picture.
     * @param  Program  $program  Its program.
     */
    public function __construct(
        public ProgramPicture $picture,
        public Program $program,
    ) {}

    /**
     * The people its program is for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return (new ProgramsFor($this->program->audience))->audience();
    }

    /**
     * Its program, whose list of instructors changes it.
     */
    #[\Override]
    public function instructedProgramKey(): int
    {
        return $this->program->id;
    }
}
