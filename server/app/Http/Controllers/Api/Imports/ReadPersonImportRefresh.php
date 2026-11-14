<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Resources\Imports\ImportRun;
use App\Models\People\Person;
use App\Services\Imports\ImportRuns;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a run that brought one person up to date (docs/design.md MIG-29), under the permission that
 * starts one, so whoever asked for a refresh can see whether it finished or failed, and why. A run that
 * waits or runs while nobody works it, its worker gone or never come, reads as failed, saying which, as
 * the next start of its source would record it. A run that was not a refresh of that person is answered
 * as not found.
 */
final readonly class ReadPersonImportRefresh
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  HoldingNames  $names  Whether the caller may see the name of each person a run names.
     */
    public function __construct(
        private ImportRuns $runs,
        private HoldingNames $names,
    ) {}

    /**
     * The run.
     *
     * @param  Request  $request  The call, which names its caller.
     * @param  Person  $personId  The person the path named.
     * @param  ImportRunRecord  $importRunId  The run the path named.
     * @return ImportRun|Refusal A refusal with code `notFound` for a run that did not bring this person up to date.
     */
    public function __invoke(Request $request, Person $personId, ImportRunRecord $importRunId): ImportRun|Refusal
    {
        if ($importRunId->personId !== $personId->id) {
            return StandardRefusals::notFound();
        }

        return ImportRun::of($this->runs->views([$this->runs->asNow($importRunId)])[0], $this->names->idsShownTo(Caller::of($request)));
    }
}
