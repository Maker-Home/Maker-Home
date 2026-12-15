<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\ReadProgramRequest;
use App\Http\Resources\Programs\Program;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Programs\ProgramListVisibility;
use App\Services\Programs\ProgramResources;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Read a program (docs/design.md EVT-1, AGE-4, EVT-17): its prices, materials fee, length and seats, with a
 * line for every age band as the bands are set now, a band with no line of its own reading alone, its next
 * session and what it is to the caller. Anyone reads a program not retired whole, whatever its audience, a
 * visitor too, who is given nothing that concerns its instructors (POR-8). A caller who holds the
 * permission for every program reads a retired one too; to anyone else a retired program is answered as an id
 * that names none.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): its coming sessions, the first page of
 * the list listProgramSessions goes on from. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it.
 */
final readonly class ReadProgram
{
    /**
     * @param  ProgramResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  ProgramListVisibility  $visibility  Whether the caller reads the program.
     */
    public function __construct(
        private ProgramResources $resources,
        private IncludeReader $includes,
        private ProgramListVisibility $visibility,
    ) {}

    /**
     * The program.
     *
     * @param  ReadProgramRequest  $request  The includes named, and the caller.
     * @param  ProgramRecord|ProgramForAudience  $programId  The program the path names.
     * @return Program|Refusal A refusal with code `notFound` for a retired program to a caller who does not read every
     *                         program.
     */
    public function __invoke(ReadProgramRequest $request, ProgramRecord|ProgramForAudience $programId): Program|Refusal
    {
        $caller = Caller::of($request);
        $reads = $this->visibility->readsProgram($caller, $programId);
        if ($reads instanceof Refusal) {
            ResponseWithheld::mark($request);

            return $reads;
        }
        $record = ProgramForAudience::programOf($programId);
        $program = $this->resources->program($record, $caller);

        return $request->sentInclude() ? $program->withIncluded($this->includes->read($caller, $record, $record->publicId(), $request->includes())) : $program;
    }
}
