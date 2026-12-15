<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\PathRecordResolver;
use App\Models\Programs\Program;
use App\Support\Programs\ProgramForAudience;

/**
 * Resolves `programId` in a path (docs/design.md SEC-10, EVT-17): a program, retired or not, by its public
 * id. A program offered is given as {@see ProgramForAudience}, which the permission function reaches through
 * `audience` for the people who can come to it; a retired one as its plain record, which only a caller who
 * holds the permission for every program reaches, so a reader by the relationship is answered not found.
 * Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class ProgramPathResolver implements PathRecordResolver
{
    /**
     * @param  Programs  $programs  The programs.
     */
    public function __construct(private Programs $programs) {}

    /**
     * The program an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Program|ProgramForAudience|null
    {
        $program = $this->programs->record($value);
        if ($program === null) {
            return null;
        }

        return $program->retired_at === null ? new ProgramForAudience($program) : $program;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
