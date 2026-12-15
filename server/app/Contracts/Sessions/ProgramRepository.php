<?php

declare(strict_types=1);

namespace App\Contracts\Sessions;

use App\Support\Sessions\ProgramDetails;

/**
 * How another part reads a program, the reusable definition of a class (docs/design.md EVT-1): by its
 * public id, or by the row keys an event holds. Both answer a retired program too, since a session that
 * names one keeps it.
 */
interface ProgramRepository
{
    /**
     * The program a public id names, retired or not.
     *
     * @param  string  $programId  The program's public id.
     * @return ?ProgramDetails The program, with `retired` true where it is retired, or null where the id names no program.
     */
    public function find(string $programId): ?ProgramDetails;

    /**
     * The programs that row keys name, retired ones included. A key that names no program is not among them.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ProgramDetails> Each program by its row key.
     */
    public function getByKeys(array $keys): array;

    /**
     * The name of every program in use, not retired, found in one statement.
     *
     * @return array<string, string> Each name by the program's public id.
     */
    public function listNamesInUse(): array;
}
