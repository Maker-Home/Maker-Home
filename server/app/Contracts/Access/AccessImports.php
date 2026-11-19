<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Models\People\Person;
use App\Services\Access\AccessDecision;

/**
 * What the access decision reads of the import (docs/design.md MIG-24, ACC-2 step 5): whether a person's
 * record came from an import source. The imports part implements it. It answers a fact as it stands and
 * decides nothing: what it means at a door is {@see AccessDecision}'s alone. It writes nothing.
 */
interface AccessImports
{
    /**
     * Whether a person's record came from an import source: a live link of the import leads to it.
     *
     * @param  Person  $person  The person.
     */
    public function cameFromImport(Person $person): bool;
}
