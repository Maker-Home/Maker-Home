<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Support\Api\Caller;
use App\Support\Violations\ViolationPlace;

/**
 * Which violations a caller reaches by a permission that may be limited to an area (docs/design.md VIO-9,
 * PRM-5): every one for a caller who holds it for every record, and otherwise those whose place is under the
 * areas their limited holdings name, every area inside each included. A violation that names no place is
 * reached only by a holder for every record.
 */
final readonly class ViolationAuthorization
{
    /**
     * @param  LimitedAuthorization  $limits  Which areas a caller's limited holdings name.
     * @param  Areas  $areas  The areas inside each.
     */
    public function __construct(
        private LimitedAuthorization $limits,
        private Areas $areas,
    ) {}

    /**
     * Null where the caller holds the permission for every record; otherwise the row keys of the areas their
     * limits reach, every area inside each included, which is none where they name none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @return ?list<int>
     */
    public function areaKeys(Caller $caller, Permission $permission): ?array
    {
        $named = $this->limits->listLimitedRecordIds($caller, $permission, HoldingLimitType::Area);

        return $named === null ? null : $this->areas->keysWithin($named);
    }

    /**
     * Whether a place is in the caller's reach by a permission: every place for a holder for every record, and
     * otherwise only a place under their areas.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  ViolationPlace  $place  The place.
     */
    public function isAuthorizedForPlace(Caller $caller, Permission $permission, ViolationPlace $place): bool
    {
        $keys = $this->areaKeys($caller, $permission);
        if ($keys === null) {
            return true;
        }
        $area = $place->area !== null ? $place->area->id : ($place->tool === null ? null : self::toolArea($place->tool));

        return $area !== null && in_array($area, $keys, true);
    }

    /**
     * An area not retired by its public id, as a place a violation may name; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function area(string $publicId): ?Area
    {
        return Area::query()->where('public_id', $publicId)->whereNull('retired_at')->first();
    }

    /**
     * The row key of the area a tool belongs to; null for none.
     *
     * @param  Tool  $tool  The tool.
     */
    private static function toolArea(Tool $tool): ?int
    {
        return $tool->area_id;
    }
}
