<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Enums\Integrations\Capability;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Undo a link of a source's record to a person made by mistake (docs/design.md MIG-3, R253), with a fresh
 * proof each time: every record of that source that leads to the person stops leading there. The
 * person's details stay as they stand, the source is no longer in charge of them, and the record waits
 * to be linked again by hand, to the right person. A person the caller may not reach, or one no record
 * of the source leads to, is answered as not found.
 */
final readonly class UnlinkImportedRecord
{
    /**
     * @param  HandLinks  $links  Undoes the link.
     */
    public function __construct(private HandLinks $links) {}

    /**
     * Undo it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  InstalledProvider  $providerId  The import source the path named.
     * @return null|Refusal A refusal: `notFound` for a provider that is not an import source in use or a
     *                      person no record of it leads to; `runInProgress` while a run of the source
     *                      waits or runs.
     */
    public function __invoke(Person $personId, InstalledProvider $providerId): ?Refusal
    {
        if ($providerId->recordId === null || $providerId->manifest->capability !== Capability::ImportSource) {
            return StandardRefusals::notFound();
        }
        $undone = $this->links->unlinkPerson($providerId, $personId);

        return $undone instanceof Refusal ? $undone : null;
    }
}
