<?php

declare(strict_types=1);

namespace App\Enums\Programs;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a program (docs/design.md API-25, R577, EVT-1): what a caller may ask for by name in
 * `include`, answered beside the program under `included`. Each is the first page of a list of the program's that
 * has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum ProgramInclude: string implements RecordIncludeName
{
    /** The program's coming sessions, from today, the soonest first, twenty to a page, as listProgramSessions lists them. */
    case Sessions = 'sessions';

    /** The chat channels synced with the people who completed the program, by the channel's name, fifty to a page, as listDirectorySyncs lists them with the set completedProgram and the program as its filters. */
    case DirectorySyncs = 'directorySyncs';

    /**
     * The read of a program.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readProgram';
    }
}
