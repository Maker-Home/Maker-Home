<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ImportLinks;

use App\Enums\Integrations\Capability;
use App\Http\Resources\Imports\UndoneImportLinks;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Undo a link of a source's record to a person made by mistake (docs/design.md MIG-3, R253), with a standing
 * reauthentication: every record of that source that leads to the person stops leading there, and so do
 * the links of those records' memberships. The person's details stay as they stand, the source is no
 * longer in charge of them, and the record waits to be linked again by hand, to the right person; the
 * next run then places its memberships afresh for that person. The person leaves a household the source
 * brought, and the answer names it: their place closes today. One who pays for it stays, and the answer
 * names it as theirs still, until a run gives it another payer and takes them out. A chat account the
 * import tied to them from those records is untied; one tied by hand stays theirs. The memberships no
 * record of the source leads to now stay as they are and are answered, for an admin to settle. A person
 * the caller may not reach is refused; one no record of the source leads to is answered as not found. While the
 * server's upgrade has not yet let a link end or follow its person, it is refused as unavailable.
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
     * @param  InstalledPlugin  $pluginId  The import source the path named.
     * @return UndoneImportLinks|Refusal A refusal: `notFound` for a plugin that is not an import source
     *                                   in use or a person no record of it leads to; `runInProgress`
     *                                   while a run of the source waits or runs; `unavailable` while a
     *                                   migration the import's links need is pending.
     */
    public function __invoke(Person $personId, InstalledPlugin $pluginId): UndoneImportLinks|Refusal
    {
        if ($pluginId->recordId === null || $pluginId->manifest->capability !== Capability::ImportSourceInterface) {
            return StandardRefusals::notFound();
        }
        $undone = $this->links->unlinkPerson($pluginId, $personId);

        return $undone instanceof Refusal ? $undone : UndoneImportLinks::of($personId->publicId(), $undone);
    }
}
