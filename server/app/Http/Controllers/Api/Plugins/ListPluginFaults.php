<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Plugins;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Plugins\PluginFault;
use App\Http\Resources\Plugins\PluginFaultList;
use App\Services\Integrations\PluginFaults;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * List a plugin's recent faults (docs/design.md INT-11, ADM-4, OPS-4): each time it threw, timed out or
 * answered nonsense at the boundary of its contract, the newest first, for as long as faults are kept.
 */
final readonly class ListPluginFaults
{
    /**
     * @param  PluginFaults  $faults  The faults.
     */
    public function __construct(private PluginFaults $faults) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  InstalledPlugin  $pluginId  The plugin the path named.
     * @return PluginFaultList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, InstalledPlugin $pluginId): PluginFaultList|Refusal
    {
        $page = $this->faults->page($pluginId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PluginFaultList(array_map(PluginFault::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
