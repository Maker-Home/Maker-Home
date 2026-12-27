<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Imports\ImportComparisonRow;
use App\Services\Imports\ImportRunComparisonInclude;
use App\Support\Api\Page;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;

/**
 * List a run's comparison with its source (MIG-3), in its order: each count or total on both sides. Empty until the
 * run finishes. The run's read gives the first page as an include, and an admin's page of the run goes on from its
 * cursor.
 */
final readonly class ListImportRunComparisonRows
{
    /**
     * @param  ImportRunComparisonInclude  $comparison  The comparison rows, paged as the run's include pages them.
     */
    public function __construct(private ImportRunComparisonInclude $comparison) {}

    /**
     * One page of the comparison rows.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  ImportRunRecord  $importRunId  The run the path named.
     * @return Page<ImportComparisonRow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, ImportRunRecord $importRunId): Page|Refusal
    {
        return $this->comparison->page($importRunId, $request->page());
    }
}
