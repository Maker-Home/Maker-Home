<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\ReadImportRunRequest;
use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\Includes\IncludeReader;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Imports\ImportRunRecord;

/**
 * Read one import run (MIG-3): where it stands, its counts, and how many records it could not place.
 *
 * A caller names in `include` what to give beside it (API-25): its comparison with its source, the first page of
 * listImportRunComparisonRows. The answer then carries `included`, `includable` and `includeWaiting`; without
 * `include` the run alone is answered.
 */
final readonly class ReadImportRun
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private ImportRuns $runs,
        private PersonMentions $mentions,
        private IncludeReader $includes,
    ) {}

    /**
     * The run.
     *
     * @param  ReadImportRunRequest  $request  The includes named, and the caller.
     * @param  ImportRunRecord  $importRunId  The run the path named.
     */
    public function __invoke(ReadImportRunRequest $request, ImportRunRecord $importRunId): ImportRun
    {
        $caller = Caller::of($request);
        $answer = ImportRun::of($this->runs->views([$importRunId])[0], $this->mentions->idsGivenTo($caller));

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read($caller, $importRunId, $importRunId->publicId, $request->includes())) : $answer;
    }
}
