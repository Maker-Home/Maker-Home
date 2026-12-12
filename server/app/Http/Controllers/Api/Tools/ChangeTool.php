<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceResources;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;

/**
 * Change a tool (docs/design.md ACC-29, D284, ACC-9): any of its name, its area, and how its sessions run
 * and for how long, which changes no session open at it. An admin presses Edit on the
 * Tools page. A new area is asked for as well as the tool, so an area's steward moves a tool only within
 * their own area, and a tool given no area is a system admin's alone. A retired tool takes no change.
 */
final readonly class ChangeTool
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  NamedPlaces  $places  The area the body names.
     * @param  PlaceResources  $resources  The tool's answer.
     */
    public function __construct(
        private Tools $tools,
        private NamedPlaces $places,
        private PlaceResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeToolRequest  $request  What changes.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `unknownReference` for an area not found,
     *                      `permissionMissing` for no area from a caller who may change tools only in
     *                      some areas, or `notFound` for a tool that is retired.
     */
    public function __invoke(ChangeToolRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $caller = Caller::of($request);
        $area = $request->changesArea() ? $this->places->areaOrNone($caller, Permission::AccessToolEdit, $request->areaId(), 'areaId') : null;
        if ($area instanceof Refusal) {
            return $area;
        }
        $tool = $this->tools->change($toolId, new ToolChange($request->name(), $request->changesArea(), $area, $request->sessionMode(), $request->sessionSeconds()));

        return $tool instanceof Refusal ? $tool : $this->resources->tool($tool, $caller);
    }
}
