<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * An import source's section of its plugin's page (docs/design.md MIG-3, MIG-25, R575): what the page
 * needs to begin, and of the runs themselves only how many records wait for a person, which the admin
 * home says too; the runs it reads by `listImportRuns`, `readImportRun` and `listUnplacedRecords`.
 * Answered only to a caller who may view imports.
 */
final readonly class ImportRunsSection
{
    /**
     * @param  PublicId  $pluginId  The import source's id, which the runs are filtered by.
     * @param  bool  $mayStartRuns  Whether the caller may start a run (`startImportRun`).
     * @param  bool  $mayLinkRecords  Whether the caller may link a record a run could not place to a person (`linkImportedRecord`).
     * @param  bool  $mayUnlinkRecords  Whether the caller may undo such a link (`unlinkImportedRecord`).
     * @param  bool  $maySettleGoneRecords  Whether the caller may settle a record the source no longer gives (`settleGoneImportRecord`).
     * @param  bool  $mayRefreshPeople  Whether the caller may bring one person up to date from the source (`refreshPersonFromImport`).
     * @param  int  $waitingForAPerson  How many records the newest finished run of the whole source left waiting for a person: one it could not place that nobody has linked since, and one the source no longer gives that nobody has settled. Worked out as it is read.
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
