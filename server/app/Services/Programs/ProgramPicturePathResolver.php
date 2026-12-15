<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\PathRecordResolver;
use App\Models\Programs\Program;
use App\Support\Programs\ProgramForAudience;
use App\Support\Programs\ProgramPictureInPath;

/**
 * Resolves `programPictureId` in a path (docs/design.md SEC-10, EVT-1, EVT-38): the picture the program that
 * comes before it in the path has now, by its public id, so one program's path never reaches another's
 * picture, and a picture since replaced or removed is not found. It is reached as its program is
 * ({@see ProgramPictureInPath}); whether the caller may reach it is the operation's to answer, asked next.
 */
final readonly class ProgramPicturePathResolver implements PathRecordResolver
{
    /**
     * @param  ProgramPictures  $pictures  The pictures.
     */
    public function __construct(private ProgramPictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The program, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ProgramPictureInPath
    {
        $named = $resolvedBefore['programId'] ?? null;
        if (! $named instanceof Program && ! $named instanceof ProgramForAudience) {
            return null;
        }
        $program = ProgramForAudience::programOf($named);
        $picture = $this->pictures->find($program->id, $value);

        return $picture === null ? null : new ProgramPictureInPath($picture, $program);
    }

    /**
     * The record it is a part of: it narrows to the `programId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'programId';
    }
}
