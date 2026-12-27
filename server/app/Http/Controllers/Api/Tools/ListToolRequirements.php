<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Areas\AreaRequirement;
use App\Models\Tools\Tool;
use App\Services\Tools\ToolRequirementsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what a tool requires (ACC-30): the agreements and the ID check a person must have to use it, in order:
 * what its area lists, then what each area above lists, the nearest first; a tool in no area asks what every area
 * at the top that is not retired lists. Each agreement and the ID check once, each naming the area it comes from.
 * It is given to every caller who may read the tool. The tool's read gives the first page as an include, and an
 * admin's page of the tool goes on from its cursor to draw every row.
 */
final readonly class ListToolRequirements
{
    /**
     * @param  ToolRequirementsInclude  $requirements  The requirements, paged as the tool's include pages them.
     */
    public function __construct(private ToolRequirementsInclude $requirements) {}

    /**
     * One page of what the tool requires.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Tool  $toolId  The tool the path named.
     * @return Page<AreaRequirement>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Tool $toolId): Page|Refusal
    {
        return $this->requirements->page($toolId, $request->page());
    }
}
