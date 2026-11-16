<?php

declare(strict_types=1);

namespace App\Services\Shops;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Shops\Shop;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The shops, tools and areas that an operation's body names (docs/design.md ACC-29, PRM-5, SEC-10): each
 * found, not retired, taken for update until the operation's transaction ends, and asked of the one
 * permission function with the operation's own permission. One that does not exist, is retired, or is
 * not the caller's is answered alike, `unknownReference`, so a shop steward cannot tell another shop's
 * record from none. A body that names no shop gives a record that belongs to none, which only a caller
 * who holds the permission for every record may make, and anyone else is refused `permissionMissing`.
 */
final readonly class NamedPlaces
{
    /**
     * @param  Shops  $shops  Finds a shop.
     * @param  Tools  $tools  Finds a tool.
     * @param  Areas  $areas  Finds an area.
     * @param  PermissionAnswer  $permissions  Whether the caller reaches each.
     */
    public function __construct(
        private Shops $shops,
        private Tools $tools,
        private Areas $areas,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The shop a body names, or none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  ?string  $shopId  The shop's id as sent; null where the body names none.
     * @param  string  $field  The field that named it.
     * @return Shop|Refusal|null Null for none, where the caller holds the permission for every record;
     *                           otherwise a refusal with code `permissionMissing` for none, or
     *                           `unknownReference` for a shop not found.
     */
    public function shop(Caller $caller, Permission $permission, ?string $shopId, string $field): Shop|Refusal|null
    {
        if ($shopId === null) {
            $every = $this->permissions->holdsForEveryRecord($caller, $permission);

            return $every === true ? null : $every;
        }
        $shop = $this->shops->inUseForUpdate($shopId);

        return $this->reached($caller, $permission, $shop, $field, 'There is no such shop.') ?? $shop ?? throw new \LogicException('A shop reached is there.');
    }

    /**
     * The tool a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $toolId  The tool's id as sent.
     * @param  string  $field  The field that named it.
     * @return Tool|Refusal A refusal with code `unknownReference` for a tool not found.
     */
    public function tool(Caller $caller, Permission $permission, string $toolId, string $field): Tool|Refusal
    {
        $tool = $this->tools->inUseForUpdate($toolId);

        return $this->reached($caller, $permission, $tool, $field, 'There is no such tool.') ?? $tool ?? throw new \LogicException('A tool reached is there.');
    }

    /**
     * The area a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $areaId  The area's id as sent.
     * @param  string  $field  The field that named it.
     * @return Area|Refusal A refusal with code `unknownReference` for an area not found.
     */
    public function area(Caller $caller, Permission $permission, string $areaId, string $field): Area|Refusal
    {
        $area = $this->areas->inUseForUpdate($areaId);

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
