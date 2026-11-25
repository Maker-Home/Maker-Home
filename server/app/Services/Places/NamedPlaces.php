<?php

declare(strict_types=1);

namespace App\Services\Places;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The tools and areas that an operation's body names (docs/design.md ACC-29, PRM-5, SEC-10, D284): each
 * found, not retired, taken for update until the operation's transaction ends, and asked of the one
 * permission function with the operation's own permission. One that does not exist, is retired, or is
 * not the caller's is answered alike, `unknownReference`, so an area's steward cannot tell a record
 * outside their area from none. A body that names no area gives a record at the top or in no area, which
 * only a caller who holds the permission for every record may make, and anyone else is refused
 * `permissionMissing`.
 */
final readonly class NamedPlaces
{
    /**
     * @param  Tools  $tools  Finds a tool.
     * @param  Areas  $areas  Finds an area.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches each.
     */
    public function __construct(
        private Tools $tools,
        private Areas $areas,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The area a body names, or none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  ?string  $areaId  The area's id as sent; null where the body names none.
     * @param  string  $field  The field that named it.
     * @return Area|Refusal|null Null for none, where the caller holds the permission for every record;
     *                           otherwise a refusal with code `permissionMissing` for none, or
     *                           `unknownReference` for an area not found.
     */
    public function areaOrNone(Caller $caller, Permission $permission, ?string $areaId, string $field): Area|Refusal|null
    {
        if ($areaId === null) {
            $every = $this->permissions->holdsForEveryRecord($caller, $permission);

            return $every === true ? null : $every;
        }

        return $this->area($caller, $permission, $areaId, $field);
    }

    /**
     * The tool a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $toolId  The tool's id as sent.
     * @param  string  $field  The field that named it.
     * @param  list<int>  $kept  The row keys of the tools already on the record the body saves: one of them,
     *                           sent again, is found but not asked of the permission, since the caller keeps
     *                           it and does not newly name it.
     * @return Tool|Refusal A refusal with code `unknownReference` for a tool not found.
     */
    public function tool(Caller $caller, Permission $permission, string $toolId, string $field, array $kept = []): Tool|Refusal
    {
        $tool = $this->tools->inUseForUpdate($toolId);
        if ($tool !== null && in_array($tool->id, $kept, true)) {
            return $tool;
        }

        return $this->reached($caller, $permission, $tool, $field, 'There is no such tool.') ?? $tool ?? throw new \LogicException('A tool reached is there.');
    }

    /**
     * The area a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $areaId  The area's id as sent.
     * @param  string  $field  The field that named it.
     * @param  list<int>  $kept  The row keys of the areas already on the record the body saves: one of them,
     *                           sent again, is found but not asked of the permission, since the caller keeps
     *                           it and does not newly name it.
     * @return Area|Refusal A refusal with code `unknownReference` for an area not found.
     */
    public function area(Caller $caller, Permission $permission, string $areaId, string $field, array $kept = []): Area|Refusal
    {
        $area = $this->areas->inUseForUpdate($areaId);
        if ($area !== null && in_array($area->id, $kept, true)) {
            return $area;
        }

        return $this->reached($caller, $permission, $area, $field, 'There is no such area.') ?? $area ?? throw new \LogicException('An area reached is there.');
    }

    /**
     * Null where the caller reaches the record; otherwise the refusal: that the second factor is needed
     * where only that stands in the way, and `unknownReference` for anything else.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  ?object  $record  The record found; null for none.
     * @param  string  $field  The field that named it.
     * @param  string  $words  What the field's refusal says.
     */
    private function reached(Caller $caller, Permission $permission, ?object $record, string $field, string $words): ?Refusal
    {
        $answer = $record === null ? null : $this->permissions->forRecord($caller, $permission, $record);
        if ($answer === true) {
            return null;
        }
        if ($answer instanceof Refusal && $answer->code === RefusalCode::SecondFactorNeeded) {
            return $answer;
        }

        return new Refusal(RefusalCode::UnknownReference, $words.' Choose one from the list.', "{$field} names no record the caller may use here.", [$field => $words]);
    }
}
