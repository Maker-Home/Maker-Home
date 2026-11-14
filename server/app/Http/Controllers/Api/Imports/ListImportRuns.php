<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\ListImportRunsRequest;
use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Imports\ImportRunView;
use App\Support\Refusal;

/**
 * List the import runs (docs/design.md MIG-3, MIG-6): every run, the newest first, kept to one source or
 * one state where asked, each with its comparison. A run that ended is removed, with what it could not
 * place, once it is older than a setting keeps runs; each source's latest finished run stays, whatever
 * its age.
 */
final readonly class ListImportRuns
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
     * One page of the runs.
     *
     * @param  ListImportRunsRequest  $request  The filters and the page.
     * @return Page<ImportRun>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListImportRunsRequest $request): Page|Refusal
    {
        $page = $this->runs->page($request->filter(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $nameable = $this->names->idsShownTo(Caller::of($request));

        return new Page(array_map(static fn (ImportRunView $view): ImportRun => ImportRun::of($view, $nameable), $page->items), $page->nextCursor);
    }
}
