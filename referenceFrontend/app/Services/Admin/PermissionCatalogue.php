<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ApiTags;
use App\ApiClient\Area;
use App\ApiClient\BuiltInHolder;
use App\ApiClient\PendingCall;
use App\ApiClient\Permission;
use App\ApiClient\PermissionKey;
use App\ApiClient\PermissionList;
use App\ApiClient\PermissionRows;
use App\ApiClient\PersonPermission;
use App\ApiClient\PersonPermissionList;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\Support\Admin\Permissions\PermissionGrid;
use Illuminate\Container\Attributes\Scoped;
use Psr\Log\LoggerInterface;

/**
 * The catalogue of permissions, whole, as `listPermissions` answers it (docs/design.md PRM-1, PRM-8), and
 * the grid every screen that shows or sets permissions draws it in: the permissions read from the API, and
 * the rows, the tags, the areas and the holders of built-in permissions as the generated client carries
 * them. No call reads the contract. The catalogue caps the list, so its largest page holds every permission and it is
 * read in one call; it reads on from a cursor only where the API gives one. A page that reads it with other things asks for the
 * first page of each list it draws ({@see askAll()}, {@see askRoles()}, {@see askGranted()}), which is then
 * sent with the page's other reads and read from that call; one instance serves the request.
 */
#[Scoped]
final class PermissionCatalogue
{
    /** The page asked for of the roles and of what a person holds, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** The most pages read. */
    private const int MOST_PAGES = 10;

    /** @var ?PendingCall<PermissionList> The catalogue's first page, asked in the request's pool; null where it was not. */
    private ?PendingCall $askedPermissions = null;

    /** @var ?PendingCall<RoleList> The roles' first page, asked in the request's pool; null where it was not. */
    private ?PendingCall $askedRoles = null;

    /** @var array<string, PendingCall<PersonPermissionList>> The first page of what a person holds, asked in the request's pool, by the person's id. */
    private array $askedGranted = [];

    /**
     * @param  ApiClient  $api  The API.
     * @param  LoggerInterface  $log  Where the grid logs what it leaves out.
     * @param  ?ApiPool  $pool  The request's reads sent together; null for one made by hand over a client
     *                          of its own, which reads each page alone.
     */
    public function __construct(private readonly ApiClient $api, private readonly LoggerInterface $log, private readonly ?ApiPool $pool = null) {}

    /**
     * Ask for the first page of the catalogue in the request's pool, so {@see all()} reads it from that call.
     */
    public function askAll(): void
    {
        $this->askedPermissions ??= $this->pool?->listPermissions(null, self::catalogueSize());
    }

    /**
     * Ask for the first page of the roles in the request's pool, so {@see roles()} reads it from that call.
     */
    public function askRoles(): void
    {
        $this->askedRoles ??= $this->pool?->listRoles(null, self::PAGE_SIZE);
    }

    /**
     * Ask for the first page of the permissions a person holds in the request's pool, so {@see listGranted()}
     * reads it from that call.
     *
     * @param  string  $personId  The person.
     */
    public function askGranted(string $personId): void
    {
        if ($this->pool !== null && ! isset($this->askedGranted[$personId])) {
            $this->askedGranted[$personId] = $this->pool->listPersonPermissions($personId, null, self::PAGE_SIZE);
        }
    }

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
            $list = $page === 0 && $this->askedPermissions !== null ? $this->askedPermissions->answer() : $this->api->listPermissions($cursor, self::catalogueSize());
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
     * How many permissions the catalogue holds, which is the largest page its list gives.
     */
    private static function catalogueSize(): int
    {
        return count(PermissionKey::cases());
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
            $list = $page === 0 && $this->askedRoles !== null ? $this->askedRoles->answer() : $this->api->listRoles($cursor, self::PAGE_SIZE);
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
    public function listGranted(string $personId): array|Refusal
    {
        $held = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $page === 0 && isset($this->askedGranted[$personId]) ? $this->askedGranted[$personId]->answer() : $this->api->listPersonPermissions($personId, $cursor, self::PAGE_SIZE);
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
    public function listGrantedByRoles(string $personId): array|Refusal
    {
        $held = $this->listGranted($personId);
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
