<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\ChangeToolRequest;
use App\Http\Resources\Tools\Tool;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Shops\NamedPlaces;
use App\Services\Shops\PlaceAnswers;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;

/**
 * Change a tool (docs/design.md ACC-29): any of its name, its shop and its area. An admin presses Edit
 * on the Tools page. A new shop is asked for as well as the tool, so a shop steward moves a tool only
 * within their own shop, and a tool given no shop is a system admin's alone. A retired tool takes no
 * change.
 */
final readonly class ChangeTool
{
    /**
     * @param  Tools  $tools  The tools.
     * @param  NamedPlaces  $places  The shop and the area the body names.
     * @param  PlaceAnswers  $answers  The tool's answer.
     */
    public function __construct(
        private Tools $tools,
        private NamedPlaces $places,
        private PlaceAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeToolRequest  $request  What changes.
     * @param  ToolRecord  $toolId  The tool the path named.
     * @return Tool|Refusal A refusal with code `unknownReference` for a shop or an area not found,
     *                      `permissionMissing` for no shop from a caller who may change tools only in
     *                      some shops, or `notFound` for a tool that is retired.
     */
    public function __invoke(ChangeToolRequest $request, ToolRecord $toolId): Tool|Refusal
    {
        $caller = Caller::of($request);
        $shop = $request->changesShop() ? $this->places->shop($caller, Permission::AccessToolManage, $request->shopId(), 'shopId') : null;
        if ($shop instanceof Refusal) {
            return $shop;
        }
        $area = $request->changesArea() && $request->areaId() !== null ? $this->places->area($caller, Permission::AccessToolManage, $request->areaId(), 'areaId') : null;
        if ($area instanceof Refusal) {
            return $area;
        }
        $tool = $this->tools->change($toolId, new ToolChange($request->name(), $request->changesShop(), $shop, $request->changesArea(), $area));

        return $tool instanceof Refusal ? $tool : $this->answers->tool($tool, $caller);
    }
}
