<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Permission;
use App\ApiClient\PermissionLevel;
use App\ApiClient\Refusal;

/**
 * The catalogue of permissions, whole, as `listPermissions` answers it (docs/design.md PRM-1, PRM-8):
 * for a form that offers a choice from it, the role form's permissions that stand apart and the
 * permissions a key is given. The catalogue is a few dozen rows, so it is read in pages of the largest
 * size until the API says there are no more.
 */
final readonly class PermissionCatalogue
{
    /** The page asked for, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** The most pages read. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * Every permission of the catalogue.
     *
     * @return list<Permission>|Refusal
     */
    public function all(): array|Refusal
    {
        $permissions = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listPermissions($cursor, self::PAGE_SIZE);
            if ($list instanceof Refusal) {
                return $list;
            }
            $permissions = [...$permissions, ...$list->items];
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $permissions;
    }

    /**
     * The permissions that stand apart from the levels, which a role carries one by one (PRM-2, PRM-3).
     *
     * @param  list<Permission>  $permissions  The catalogue.
     * @return list<Permission>
     */
    public static function apart(array $permissions): array
    {
        return array_values(array_filter($permissions, static fn (Permission $permission): bool => $permission->level === PermissionLevel::Apart));
    }

    /**
     * The permissions a key may be given: every one that is not for a person only (PRM-14).
     *
     * @param  list<Permission>  $permissions  The catalogue.
     * @return list<Permission>
     */
    public static function forKeys(array $permissions): array
    {
        return array_values(array_filter($permissions, static fn (Permission $permission): bool => ! $permission->personOnly));
    }
}
