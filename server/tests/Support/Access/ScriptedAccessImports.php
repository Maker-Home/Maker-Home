<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\AccessImports;
use App\Models\People\Person;

/**
 * The import for a unit test of the decider: a person came from it where the test named them, and each
 * person asked about is kept.
 */
final class ScriptedAccessImports implements AccessImports
{
    /** @var list<int> The people who came from the import, by row key. */
    public array $imported = [];

    /** @var list<int> Each person asked about, by row key, in order. */
    public array $asked = [];

    /**
     * Whether the person came from the import: what the test said.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function cameFromImport(Person $person): bool
    {
        $this->asked[] = $person->id;

        return in_array($person->id, $this->imported, true);
    }
}
