<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Http\Requests\Imports\ListImportRunsRequest;
use App\Http\Resources\Imports\ImportRun;
use App\Services\Imports\ImportRuns;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Imports\ImportRunView;
use App\Support\Refusal;

/**
 * List the import runs, the newest first, each with its comparison (MIG-3, MIG-6).
 *
 * The list is kept to one source, one state or one type where asked. A run that ended is removed, with
 * what it could not place, once it is older than the setting that keeps runs; each source's latest finished
 * run stays, whatever its age.
 */
final readonly class ListImportRuns
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private ImportRuns $runs,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of the runs.
     *
     * @return Page<ImportRun>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListImportRunsRequest $request): Page|Refusal
    {
        $page = $this->runs->page($request->filter(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $mentionGiven = $this->mentions->idsGivenTo(Caller::of($request));

        return $page->withItems(array_map(static fn (ImportRunView $view): ImportRun => ImportRun::of($view, $mentionGiven), $page->items));
    }
}
