<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Imports;

use App\Contracts\Capabilities\ImportRecordLinks;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Imports\UnplacedRecord;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Page;
use App\Support\Imports\ImportRunRecord;
use App\Support\Refusal;

/**
 * List the records an import run could not place, in the order the run met them, each with the source's
 * reference for it and why, what names it, the record here it is about, what differs, the step that settles
 * it and its address at the source (MIG-3).
 *
 * Only a line of the newest finished run of the whole source is linked by hand, and whether a line has
 * been linked since is worked out as it is read. A line's address at the source is asked of the run's source
 * as it is read, where the source is on and gives addresses. A run's lines go with the run, which is
 * removed once it is older than the setting that keeps runs, the source's latest finished run excepted.
 */
final readonly class ListUnplacedRecords
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  PluginRegistry  $registry  The run's source, which gives the address of a record.
     */
    public function __construct(private ImportRuns $runs, private PluginRegistry $registry) {}

    /**
     * One page of them.
     *
     * @return Page<UnplacedRecord>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, ImportRunRecord $importRunId): Page|Refusal
    {
        $page = $this->runs->unplacedPage($importRunId, $request->page(), $this->linksOf($importRunId));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(UnplacedRecord::of(...), $page->items));
    }

    /**
     * The run's source, guarded, where it is on and gives the address of a record; null otherwise.
     */
    private function linksOf(ImportRunRecord $run): ?ImportRecordLinks
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId !== $run->pluginId) {
                continue;
            }
            if ($plugin->state !== PluginState::InUse || ! $plugin->can(ImportSourceAbility::LinksRecords)) {
                return null;
            }
            $source = $this->registry->importSource($plugin);

            return $source instanceof Refusal ? null : $source;
        }

        return null;
    }
}
