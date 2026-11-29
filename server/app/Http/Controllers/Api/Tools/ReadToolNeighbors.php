<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Tools\ReadToolNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Tools\Tool;
use App\Services\Tools\ToolList;
use App\Support\Api\Caller;

/**
 * Read where a tool stands in the list of tools (docs/design.md ADM-1, ACC-29, PRM-5): the tools before and
 * after it under the list's own filters, by name, its place and the total, so that a tool's page can step
 * through the list it was opened from. Each neighbor is named by its name, as the list's row names it. The
 * list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see ToolList::neighbors()}), which holds the list's sight: a tool outside the areas a steward's holding
 * is limited to is never a neighbor and never counted. The tool the path names is refused as reading it
 * refuses it, before anything of the list is read, and as an id that names nothing is. One the filters do
 * not keep now holds its place.
 */
final readonly class ReadToolNeighbors
{
    /**
     * @param  ToolList  $list  The list as the caller is given it.
     */
    public function __construct(
        private ToolList $list,
    ) {}

    /**
     * The tool's place.
     *
     * @param  ReadToolNeighborsRequest  $request  The list's filters.
     * @param  Tool  $toolId  The tool the path named.
     */
    public function __invoke(ReadToolNeighborsRequest $request, Tool $toolId): ListNeighbors
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $toolId);

        return ListNeighbors::of($neighbors->map(static fn (Tool $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
