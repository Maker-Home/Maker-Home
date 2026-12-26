<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An import source's section of its plugin's page: what the page needs to begin, and of the runs themselves
 * only how many records wait for a person (MIG-3, INT-6).
 *
 * Answered only to a caller who may view imports.
 */
#[Example(['pluginId' => 'Pm3xR7cV', 'mayStartRuns' => true, 'mayLinkRecords' => true, 'mayUnlinkRecords' => true, 'maySettleGoneRecords' => true, 'mayRefreshPeople' => true, 'waitingForAPerson' => 2])]
final readonly class ImportRunsSection
{
    /**
     * @param  PublicId  $pluginId  The import source's id, which the runs are filtered by.
     * @param  bool  $mayStartRuns  Whether the caller may start a run (`startImportRun`).
     * @param  bool  $mayLinkRecords  Whether the caller may link a record a run could not place to a person (`linkImportedRecord`).
     * @param  bool  $mayUnlinkRecords  Whether the caller may undo such a link (`removeImportLink`).
     * @param  bool  $maySettleGoneRecords  Whether the caller may settle a record gone from the source (`settleGoneImportRecord`).
     * @param  bool  $mayRefreshPeople  Whether the caller may bring one person up to date from the source (`refreshPersonFromImport`).
     * @param  int  $waitingForAPerson  How many records the newest finished run of the whole source left waiting for a person: one it could not place that nobody has linked since, and one gone from the source that nobody has settled. Worked out as it is read.
     */
    public function __construct(
        public PublicId $pluginId,
        public bool $mayStartRuns,
        public bool $mayLinkRecords,
        public bool $mayUnlinkRecords,
        public bool $maySettleGoneRecords,
        public bool $mayRefreshPeople,
        #[Derived] public int $waitingForAPerson,
    ) {}
}
