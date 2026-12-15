<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Programs\ReadProgram;
use App\Http\Resources\Programs\Program as ProgramResource;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Programs\ProgramForAudience;

/**
 * A program as its read gives it to the caller, built again under its row's lock, for the check of a write's
 * `If-Match` (docs/design.md API-26, EVT-1, EVT-17): what {@see ReadProgram} answers, and nothing to a caller
 * the read would refuse ({@see ProgramListVisibility::readsProgram()}): one who does not read every program, for a
 * retired program. Such a caller drew no version, and sets the program's lines apart with no tag.
 */
final readonly class ProgramRecordResource implements PathRecordResource
{
    /** The path parameter that names a program. */
    public const string PARAMETER = 'programId';

    /**
     * @param  ProgramResources  $resources  The read's answer.
     * @param  ProgramListVisibility  $visibility  Whether the read gives the caller the program.
     */
    public function __construct(
        private ProgramResources $resources,
        private ProgramListVisibility $visibility,
    ) {}

    /**
     * Lock the program the path names, and answer it as its read would; nothing where the read would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the program among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ProgramResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if ((! $named instanceof Program && ! $named instanceof ProgramForAudience) || $this->visibility->readsProgram($caller, $named) !== true) {
            return null;
        }
        $locked = Program::query()->whereKey(ProgramForAudience::programOf($named)->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->resources->program($locked, $caller);
    }
}
