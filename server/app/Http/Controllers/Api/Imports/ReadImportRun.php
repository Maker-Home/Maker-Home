<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Imports\ImportRunRecord;
use Illuminate\Http\Request;

/**
 * Read one import run and its comparison (docs/design.md MIG-3): its counts on both sides, and how many
 * records it could not place.
 */
final readonly class ReadImportRun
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
     * @param  ImportRunRecord  $importRunId  The run the path named.
     */
    public function __invoke(Request $request, ImportRunRecord $importRunId): ImportRun
    {
        return ImportRun::of($this->runs->views([$importRunId])[0], $this->names->idsShownTo(Caller::of($request)));
    }
}
