<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ImportLinks;

use App\Http\Requests\ImportLinks\LinkImportedRecordRequest;
use App\Http\Resources\Imports\ImportedRecordLink;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Services\Imports\ImportRuns;
use App\Support\Refusal;

/**
 * Link a source's record that a run could not place to a person by hand (docs/design.md MIG-3, R90, W-71),
 * with a standing reauthentication, since the source is then in charge of that person's details as a run's
 * link makes it (MIG-25, SEC-59). The next run brings the person up to date from the record. A person the
 * caller may not reach is refused, as an id that names nobody is.
 *
 * Only a person's record that the newest finished run of the whole source listed as not placed, or one
 * whose link was undone, and that is not linked since, is linked here, and only to a person no record of
 * that source leads to yet; either is refused with `unknownReference`. Nothing is linked while a run of
 * the source waits or runs (`runInProgress`). A person who signs in here keeps their own details, as
 * from any link.
 */
final readonly class LinkImportedRecord
{
    /**
     * @param  ImportRuns  $runs  The import sources in use.
     * @param  HandLinks  $links  Makes the link.
     */
    public function __construct(
        private ImportRuns $runs,
        private HandLinks $links,
    ) {}

    /**
     * Make the link.
     *
     * @param  LinkImportedRecordRequest  $request  The source and its record.
     * @param  Person  $personId  The person the path named.
     * @return ImportedRecordLink|Refusal A refusal: `unknownReference` for a plugin that is not an
     *                                    import source in use, a record its latest run did not list as not
     *                                    placed, or a person a record of it is linked to already;
     *                                    `runInProgress` while a run of the source waits or runs;
     *                                    `unavailable` while the migration that lets a link end is
     *                                    pending.
     */
    public function __invoke(LinkImportedRecordRequest $request, Person $personId): ImportedRecordLink|Refusal
    {
        $source = null;
        foreach ($this->runs->sources() as $one) {
            if ($one->id->value === $request->pluginId() && $one->recordId !== null) {
                $source = $one;
            }
        }
        if ($source === null) {
            return ImportRuns::notASource();
        }
        $link = $this->links->linkPerson($source, $request->sourceReference(), $personId);
        if ($link instanceof Refusal) {
            return $link;
        }

        return ImportedRecordLink::of($link, $source->id, $personId->publicId());
    }
}
