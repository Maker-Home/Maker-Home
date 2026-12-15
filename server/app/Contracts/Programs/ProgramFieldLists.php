<?php

declare(strict_types=1);

namespace App\Contracts\Programs;

use App\Support\Programs\EditableFieldItem;

/**
 * The fields each program lets its instructors set for its students, as the programs part keeps them
 * (docs/design.md EVT-1, MEM-13): read only from the program, and none while the list's migration is
 * pending.
 */
interface ProgramFieldLists
{
    /**
     * Each program's list, in its order.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<EditableFieldItem>> By the program's row key; a program that lists none is left out.
     */
    public function getListsByProgram(array $programKeys): array;
}
