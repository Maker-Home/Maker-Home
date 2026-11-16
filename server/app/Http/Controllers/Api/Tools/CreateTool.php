<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tools;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Tools\CreateToolRequest;
use App\Http\Resources\Tools\Tool;
use App\Services\Shops\NamedPlaces;
use App\Services\Shops\PlaceAnswers;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make a tool (docs/design.md ACC-29): its name, and the shop it belongs to and the area it stands in,
 * each if wanted. An admin presses Add tool on the Tools page. A shop steward makes tools in their own
 * shop alone: a shop or an area they may not reach is answered as one that does not exist, and a tool
 * that names no shop is a system admin's to make. A repeat with the same idempotency key is answered
 * with the first answer and makes nothing.
 */
final readonly class CreateTool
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
     * Make it.
     *
     * @param  CreateToolRequest  $request  Its name, its shop and its area.
     * @return Tool|Refusal A refusal with code `unknownReference` for a shop or an area not found, or
     *                      `permissionMissing` for no shop, from a caller who may make tools only in
     *                      some shops.
     */
    public function __invoke(CreateToolRequest $request): Tool|Refusal
    {
        $caller = Caller::of($request);
        $shop = $this->places->shop($caller, Permission::AccessToolManage, $request->shopId(), 'shopId');
        if ($shop instanceof Refusal) {
            return $shop;
        }
        $area = $request->areaId() === null ? null : $this->places->area($caller, Permission::AccessToolManage, $request->areaId(), 'areaId');
        if ($area instanceof Refusal) {
            return $area;
        }

        return $this->answers->tool($this->tools->create($request->name(), $shop, $area), $caller);
    }
}
