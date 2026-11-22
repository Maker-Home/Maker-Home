<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Enums\Catalogue\Permission;

/**
 * The bounds of an integration key's fields (docs/design.md API-22, INT-14), shared by the requests that
 * make and change one.
 */
final class IntegrationKeyFields
{
    /** The longest name. */
    public const int NAME_LENGTH = 100;

    /** The most permissions one key is given. */
    public const int MOST_PERMISSIONS = 100;

    /**
     * The shortest expectation of how often a key calls: the reader's preset (HW-2), well above the ten
     * seconds a stamp may lag the call it records.
     */
    public const int FEWEST_EXPECTED_SECONDS = 30;

    /** The longest expectation of how often a key calls: a year, which fits the column with room to spare. */
    public const int MOST_EXPECTED_SECONDS = 31_536_000;

    /**
     * The formats an end is accepted in: ISO 8601 with an offset or `Z`, with no fraction of a second, with
     * milliseconds or with microseconds. Laravel's rule passes a value only when it formats back to the same
     * text, so each form is named: `p` writes `Z` for UTC, where `P` writes `+00:00`.
     */
    public const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /**
     * The permissions sent, each once, in the order sent.
     *
     * @param  array<mixed>  $sent  The validated values, each a permission key.
     * @return list<Permission>
     */
    public static function permissionsOf(array $sent): array
    {
        $permissions = [];
        foreach ($sent as $value) {
            $permission = is_string($value) ? Permission::tryFrom($value) : null;
            if ($permission !== null && ! in_array($permission, $permissions, true)) {
                $permissions[] = $permission;
            }
        }

        return $permissions;
    }
}
