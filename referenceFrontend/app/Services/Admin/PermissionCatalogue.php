<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTags;
use App\ApiClient\Area;
use App\ApiClient\BuiltInHolder;
use App\ApiClient\Permission;
use App\ApiClient\PermissionRows;
use App\ApiClient\PersonPermission;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\Role;
use App\Support\Admin\Permissions\PermissionGrid;
use Psr\Log\LoggerInterface;

/**
 * The catalogue of permissions, whole, as `listPermissions` answers it (docs/design.md PRM-1, PRM-8), and
 * the grid every screen that shows or sets permissions draws it in: the permissions read from the API, and
 * the rows, the tags, the areas and the holders of built-in permissions as the generated client carries
 * them. No call reads the contract. The catalogue is a few hundred rows, so it is read in pages of the
 * largest size until the API says there are no more.
 */
final readonly class PermissionCatalogue
{
    /** The page asked for, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** The most pages read. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  LoggerInterface  $log  Where the grid logs what it leaves out.
     */
    public function __construct(private ApiClient $api, private LoggerInterface $log) {}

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
     * The grid of the whole catalogue, as the permissions component draws it.
     */
    public function grid(): PermissionGrid|Refusal
    {
        $permissions = $this->all();

        return $permissions instanceof Refusal ? $permissions : $this->gridOf($permissions);
    }

    /**
     * The grid of permissions already read.
     *
     * @param  list<Permission>  $permissions  The catalogue, as `all()` read it.
     */
    public function gridOf(array $permissions): PermissionGrid
    {
        $entries = [];
        foreach ($permissions as $permission) {
            $entries[$permission->key] = $permission->toArray();
        }
        $holders = [];
        foreach (Relationship::cases() as $relationship) {
            $holders[$relationship->value] = ['title' => $relationship->title()];
        }
        foreach (BuiltInHolder::cases() as $holder) {
            $holders[$holder->value] = ['title' => $holder->title()];
        }
        $areas = [];
        foreach (Area::cases() as $area) {
            $areas[$area->value] = $area->title();
        }

        return PermissionGrid::read($entries, PermissionRows::rows(), $holders, ApiTags::tags(), $areas, $this->log);
    }

    /**
     * Every role, each with the permissions it holds, read a page at a time: a role's form shows beside
     * each permission the other roles that hold it.
     *
     * @return list<Role>|Refusal
     */
    public function roles(): array|Refusal
    {
        $roles = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listRoles($cursor, self::PAGE_SIZE);
            if ($list instanceof Refusal) {
                return $list;
            }
            $roles = [...$roles, ...$list->items];
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $roles;
    }

    /**
     * Every permission a person holds, each with where it comes from, as `listPersonPermissions` answers
     * it, read a page at a time.
     *
     * @param  string  $personId  The person.
     * @return list<PersonPermission>|Refusal
     */
    public function held(string $personId): array|Refusal
    {
        $held = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->api->listPersonPermissions($personId, $cursor, self::PAGE_SIZE);
            if ($list instanceof Refusal) {
                return $list;
            }
            $held = [...$held, ...$list->items];
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $held;
    }

    /**
     * The permission keys a person's roles give them for every record, as their own permissions answer
     * them (`listPersonPermissions`): each given by a role, and not only by holdings limited to some
     * records. What they hold by their standing alone gives a key nothing (PRM-12), so it is not among
     * them. A maker gives a key only these.
     *
     * @param  string  $personId  The person, the caller themselves.
     * @return list<string>|Refusal
     */
    public function givenByRoles(string $personId): array|Refusal
    {
        $held = $this->held($personId);
        if ($held instanceof Refusal) {
            return $held;
        }
        $given = [];
        foreach ($held as $one) {
            if ($one->roles !== [] && $one->limitedTo === []) {
                $given[] = $one->permission;
            }
        }

        return $given;
    }
}
