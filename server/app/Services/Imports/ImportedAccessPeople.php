<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Access\AccessImports;
use App\Enums\Imports\ImportLinkType;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;

/**
 * Whether a person's record came from an import source, as the access decision reads it (docs/design.md
 * MIG-24): a live link of a person leads to it, in one statement. It writes nothing.
 */
final readonly class ImportedAccessPeople implements AccessImports
{
    /**
     * @param  ImportLinkColumns  $links  Which links still lead to their records.
     */
    public function __construct(private ImportLinkColumns $links) {}

    /**
     * Whether a live link of a person leads to them.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function cameFromImport(Person $person): bool
    {
        return $this->links->live(ImportLink::query())->where('type', ImportLinkType::Person->value)->where('person_id', $person->id)->exists();
    }
}
