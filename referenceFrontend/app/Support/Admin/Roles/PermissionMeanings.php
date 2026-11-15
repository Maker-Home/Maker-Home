<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Permission;
use App\ApiClient\Refusal;

/**
 * What each permission lets a person do, in the catalogue's own words, by the permission's key, so a
 * page names a permission by its meaning and never by its key (docs/design.md PRM-2). Where the
 * catalogue could not be read, there are no meanings, and a page shows the key in their place.
 */
final class PermissionMeanings
{
    /**
     * The meanings, by key.
     *
     * @param  list<Permission>|Refusal  $catalogue  The catalogue, or the refusal of its read.
     * @return array<string, string>
     */
    public static function of(array|Refusal $catalogue): array
    {
        if ($catalogue instanceof Refusal) {
            return [];
        }
        $meanings = [];
        foreach ($catalogue as $permission) {
            $meanings[$permission->key] = $permission->meaning;
        }

        return $meanings;
    }
}
