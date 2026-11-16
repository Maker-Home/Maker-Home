<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Hardware\HardwareLocationType;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Places\NamedPlaces;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Where hardware goes, as an operation's body names it (docs/design.md HW-5, ACC-29, D126): a tool or an
 * area of a type the hardware's type allows, found, not retired, taken for update and reached by the
 * caller with `access.hardware.manage`; and whether the caller may leave a piece located nowhere, where
 * the area it belongs to becomes the one it was added for.
 */
final readonly class HardwarePlaces
{
    /**
     * @param  NamedPlaces  $places  Finds and asks about a tool or an area.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches the area a piece was added for.
     */
    public function __construct(
        private NamedPlaces $places,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The place a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  HardwareType  $hardwareType  The hardware's type.
     * @param  HardwareLocationType  $type  The type of place.
     * @param  string  $id  Its id as sent.
     * @param  string  $field  The field of the body that holds the location, for a refusal's fields.
     * @return Tool|Area|Refusal A refusal with code `malformed` for a type of place the hardware's type
     *                           does not allow, or `unknownReference` for a place not found.
     */
    public function target(Caller $caller, HardwareType $hardwareType, HardwareLocationType $type, string $id, string $field): Tool|Area|Refusal
    {
        if (! in_array($type, $hardwareType->locationTypes(), true)) {
            return StandardRefusals::malformed([$field.'type' => 'This type of hardware cannot be located at a '.$type->value.'.']);
        }

        return $type === HardwareLocationType::Tool
            ? $this->places->tool($caller, Permission::AccessHardwareManage, $id, $field.'id')
            : $this->places->area($caller, Permission::AccessHardwareManage, $id, $field.'id');
    }

    /**
     * Whether the caller may leave a piece located nowhere: they reach the area it was added for, or,
     * where it was added for none, they hold the permission for every record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Hardware  $hardware  The piece.
     * @return true|Refusal A refusal with code `permissionMissing` for a piece added for no area, or
     *                      `notFound` for one added for an area the caller does not reach.
     */
    public function mayLeaveNowhere(Caller $caller, Hardware $hardware): true|Refusal
    {
        $area = $hardware->added_for_area_id === null ? null : $hardware->addedForArea;

        return $area === null
            ? $this->permissions->holdsForEveryRecord($caller, Permission::AccessHardwareManage)
            : $this->permissions->forRecord($caller, Permission::AccessHardwareManage, $area);
    }
}
