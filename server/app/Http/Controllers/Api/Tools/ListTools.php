<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\Tools\ListToolsRequest;
use App\Http\Resources\Tools\Tool;
use App\Services\Places\PlaceResources;
use App\Services\Tools\ToolList;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the tools (docs/design.md ACC-29, ACC-12, D284, D285): every tool the caller may see, retired ones
 * included, by name, each with its area and whether it is in service, read up the tree. The Tools page
 * reads it, and so does the form that locates hardware. An area's steward is given the tools of their own
 * area and of every area inside it alone. A row does not carry the hardware located there, which a tool's
 * read does. The page, its sight and its filters are the list's one query ({@see ToolList}), which a
 * tool's place in the list reads too.
 */
final readonly class ListTools
{
    /**
     * @param  ToolList  $list  The list as the caller is given it.
     * @param  PlaceResources  $resources  Each row.
     */
    public function __construct(
        private ToolList $list,
        private PlaceResources $resources,
    ) {}

    /**
     * One page of the tools.
     *
     * @param  ListToolsRequest  $request  The filters and the page.
     * @return Page<Tool>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListToolsRequest $request): Page|Refusal
    {
        $page = $this->list->page($request->page(), $request->listFilters(), Caller::of($request));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->toolRows($page->items));
    }
}
