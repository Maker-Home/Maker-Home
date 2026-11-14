<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Imports\UnplacedRecord;
use App\Services\Imports\ImportRuns;
use App\Support\Api\Page;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;

/**
 * List the records an import run could not place (docs/design.md MIG-3), in the order the run met them,
 * each with the source's reference for it and why, so a person settles each and nothing is guessed.
 *
 * Only a line of the newest finished run of the whole source is linked by hand or settled, and whether a
 * line has been settled since is worked out as it is read. A run's lines go with the run, which is
 * removed once it is older than a setting keeps runs, the source's latest finished run excepted.
 */
final readonly class ListUnplacedRecords
{
    /**
     * @param  ImportRuns  $runs  The runs.
     */
    public function __construct(private ImportRuns $runs) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  ImportRunRecord  $importRunId  The run the path named.
     * @return Page<UnplacedRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, ImportRunRecord $importRunId): Page|Refusal
    {
        $page = $this->runs->unplacedPage($importRunId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(UnplacedRecord::of(...), $page->items), $page->nextCursor);
    }
}
