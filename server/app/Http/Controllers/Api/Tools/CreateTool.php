<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Resources\Tools\Tool;
use App\Services\Places\NamedPlaces;
use App\Services\Places\PlaceResources;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a tool (docs/design.md ACC-29, D284): its name, and the area it belongs to if wanted. An admin
 * presses Add tool on the Tools page. An area's steward makes tools in their own area, or an area inside
 * it, alone: an area they may not reach is refused exactly as one that does not exist is refused them, and a tool in no area is
 * a system admin's to make. A repeat with the same idempotency key is answered with the first answer and
 * makes nothing. The new tool starts with each age band's default line, the setting ageBandDefaultLines.
 */
final readonly class CreateTool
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
     * Make it.
     *
     * @param  CreateToolRequest  $request  Its name and its area.
     * @return Tool|Refusal A refusal with code `unknownReference` for an area not found, or
     *                      `permissionMissing` for no area, from a caller who may make tools only in
     *                      some areas.
     */
    public function __invoke(CreateToolRequest $request): Tool|Refusal
    {
        $caller = Caller::of($request);
        $area = $this->places->areaOrNone($caller, Permission::AccessToolCreate, $request->areaId(), 'areaId');
        if ($area instanceof Refusal) {
            return $area;
        }

        return $this->resources->tool($this->tools->create($request->name(), $area, $request->sessionMode(), $request->sessionSeconds()), $caller);
    }
}
