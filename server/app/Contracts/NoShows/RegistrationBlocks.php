<?php

declare(strict_types=1);

namespace App\Contracts\NoShows;

use App\Models\NoShows\RegistrationBlock;

/**
 * The blocks from registering that hold (docs/design.md EVT-21). Nothing holds here while the migration of
 * the no-shows' records is pending.
 */
interface RegistrationBlocks
{
    /**
     * For each of some people, the approved block that holds at a moment, the one ending last where
     * several do. A block holds from its start until its end, the moment of its end counting as over.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, RegistrationBlock> By the row keys of the people a block holds for; anyone else is left out.
     */
    public function getActiveAt(array $personKeys, \DateTimeImmutable $at): array;
}
