<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Enums\Integrations\Capability;
use App\Http\Resources\Imports\UndoneImportLinks;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Undo a link of a source's record to a person made by mistake (docs/design.md MIG-3, R253), with a fresh
 * proof each time: every record of that source that leads to the person stops leading there, and so do
 * the links of those records' memberships. The person's details stay as they stand, the source is no
 * longer in charge of them, and the record waits to be linked again by hand, to the right person; the
 * next run then places its memberships afresh for that person. What the records placed for this person
 * stays as it is and is answered, for an admin to settle: the memberships no record of the source leads
 * to now, and the household the source brought that they are in. A person the caller may not reach, or
 * one no record of the source leads to, is answered as not found. While the server's upgrade has not
 * yet let a link end, it is refused as unavailable.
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
     * @return UndoneImportLinks|Refusal A refusal: `notFound` for a provider that is not an import source
     *                                   in use or a person no record of it leads to; `runInProgress`
     *                                   while a run of the source waits or runs; `unavailable` while the
     *                                   migration that lets a link end is pending.
     */
    public function __invoke(Person $personId, InstalledProvider $providerId): UndoneImportLinks|Refusal
    {
        if ($providerId->recordId === null || $providerId->manifest->capability !== Capability::ImportSource) {
            return StandardRefusals::notFound();
        }
        $undone = $this->links->unlinkPerson($providerId, $personId);

        return $undone instanceof Refusal ? $undone : UndoneImportLinks::of($personId->publicId(), $undone);
    }
}
