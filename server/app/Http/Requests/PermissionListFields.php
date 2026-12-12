<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Catalogue\Permission;
use Illuminate\Validation\Rule;

/**
 * The rule of each item of a list of permissions a holder is given whole (docs/design.md PRM-1, PRM-5, API-22):
 * a role's, a certification's carried permissions and an integration key's. Each is a key of the catalogue, and
 * the list is a set, so a key named twice is refused as invalidArgument, naming the field.
 */
final class PermissionListFields
{
    /**
     * The rules of one item of the list.
     *
     * @return list<mixed>
     */
    public static function itemRules(): array
    {
        return [Rule::enum(Permission::class), 'distinct'];
    }
}
