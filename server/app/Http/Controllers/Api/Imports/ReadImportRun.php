<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Resources\Imports\ImportRun;
use App\Models\Imports\ImportRun as ImportRunRecord;
use App\Services\Imports\ImportRuns;

/**
 * Read one import run and its comparison (docs/design.md MIG-3): its counts on both sides, and how many
 * records it could not place.
 */
final readonly class ReadImportRun
{
    /**
     * @param  ImportRuns  $runs  The runs.
     */
    public function __construct(private ImportRuns $runs) {}

    /**
     * The run.
     *
     * @param  ImportRunRecord  $importRunId  The run the path named.
     */
    public function __invoke(ImportRunRecord $importRunId): ImportRun
    {
        return ImportRun::of($this->runs->views([$importRunId])[0]);
    }
}
