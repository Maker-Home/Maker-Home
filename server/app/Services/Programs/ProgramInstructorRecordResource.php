<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Programs\ListProgramInstructors;
use App\Http\Resources\Programs\ProgramInstructor;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Programs\ProgramForAudience;

/**
 * A person on a program's list of instructors as that list gives them to the caller, their row there, built
 * again under the program's lock, for the check of a write's `If-Match` (docs/design.md API-26, EVT-17). A line
 * of the list has no read of one and is named by the program and the person together, so it is registered
 * under its type, `programInstructor`. The program's row is locked, as a change of the line locks it. Nothing is
 * answered to a caller the list would not give the line: one without the permission the list declares for
 * the program, or one who may not see the person's name, nor for a person not on the list.
 */
final readonly class ProgramInstructorRecordResource implements PathRecordResource
{
    /** The name a line of a program's instructors is registered under, the record's type. */
    public const string NAME = 'programInstructor';

    /**
     * @param  ProgramInstructors  $instructors  Who is on the list, and who is active.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares for the program.
     */
    public function __construct(
        private ProgramInstructors $instructors,
        private PersonMentions $mentions,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the program the path names, and answer the person's line as the list would; nothing where the list
     * would not give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records: the program and the person.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ProgramInstructor
    {
        $named = $path->records[ProgramRecordResource::PARAMETER] ?? null;
        $person = $path->records['personId'] ?? null;
        if ((! $named instanceof Program && ! $named instanceof ProgramForAudience) || ! $person instanceof Person || ! $this->reads->isGrantedFor($caller, ListProgramInstructors::class, $named)) {
            return null;
        }
        $locked = Program::query()->whereKey(ProgramForAudience::programOf($named)->id)->lockForUpdate()->first();
        if ($locked === null || ! $this->instructors->lists($locked, $person) || $this->mentions->givenAmong([$person], $caller) === []) {
            return null;
        }

        return ProgramInstructor::of($person, $this->instructors->activeOf($locked, [$person]) !== []);
    }
}
