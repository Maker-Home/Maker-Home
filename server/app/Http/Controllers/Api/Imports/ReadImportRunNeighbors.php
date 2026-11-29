<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\ReadImportRunNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportRunRecord;

/**
 * Read where an import run stands in the list of import runs (docs/design.md ADM-1, MIG-3): the runs before and
 * after it under the list's own filters and order, the newest first, its place and the total, so that a run's
 * page can step through the runs of its source it was opened from. The list shows every caller who may read it
 * every run, and holds back only the names of the people a run names, which no neighbor carries, so the read
 * asks the list's permission and nothing more. A run the filters no longer keep keeps its place by its own
 * order; a source id that names no source lists nothing. Each neighbor is named by when it started, as the
 * list's row gives it, and a run that has not started by those words. The list is worked out afresh and
 * nothing is kept.
 */
final readonly class ReadImportRunNeighbors
{
    /** How a neighbor's moment of starting is written: as the API writes every moment, in UTC. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** The name of a run that has not started: what its row says in place of a moment. */
    private const string NOT_STARTED = 'Not started yet';

    /**
     * @param  ImportRuns  $runs  The list.
     */
    public function __construct(private ImportRuns $runs) {}

    /**
     * The run's place.
     *
     * @param  ReadImportRunNeighborsRequest  $request  The list's filters.
     * @param  ImportRunRecord  $importRunId  The run the path named.
     *
     * @throws \LogicException When a stored id is not a public id.
     */
    public function __invoke(ReadImportRunNeighborsRequest $request, ImportRunRecord $importRunId): ListNeighbors
    {
        $neighbors = $this->runs->neighbors($importRunId, $request->filter());

        return ListNeighbors::of($neighbors->map(static fn (ImportRunRecord $run): ListNeighbor => new ListNeighbor(
            $run->publicId,
            $run->startedAt?->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT) ?? self::NOT_STARTED,
        )));
    }
}
