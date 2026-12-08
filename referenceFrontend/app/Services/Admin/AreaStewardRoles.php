<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\GivenRole;
use App\ApiClient\GivenRoleList;
use App\ApiClient\HoldingLimitType;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\Support\Admin\Roles\PowerWords;
use Illuminate\Container\Attributes\Scoped;

/**
 * An area's stewards as holdings of roles (docs/design.md ACC-29, PRM-5): every holding that counts now of a
 * role given limited to the area, read from the list of holdings (listGivenRoles, a page of the largest size
 * at a time, up to {@see MOST_PAGES}), with what each role held there lets its holder do in the area, in the
 * words the Roles page gives a role ({@see PowerWords::of()}), counted over the permissions a holding limited to
 * an area can carry; and the roles a steward can be given, those that hold any such permission. Reading it
 * asks `system.role.view` of the person, which the list of holdings, the roles and the catalogue each ask; for
 * a person without it nothing is asked. The area's page draws its Stewards section from it, and the form that
 * gives a steward offers its roles.
 *
 * It is bound for the request, and asking it twice asks once.
 */
#[Scoped]
final class AreaStewardRoles
{
    /** The page asked for, as large as a list gives (SEC-48). */
    private const int PAGE_SIZE = 200;

    /** The most pages of holdings read. */
    private const int MOST_PAGES = 5;

    /** @var ?PendingCall<GivenRoleList> The first page of holdings, asked; null until it is, or where the person may not read them. */
    private ?PendingCall $holdings = null;

    /** Whether the reads have been asked in this request. */
    private bool $asked = false;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the person may read the roles.
     * @param  PermissionCatalogue  $catalogue  The permissions and the roles, in the words the Roles page gives them.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
        private readonly PermissionCatalogue $catalogue,
    ) {}

    /**
     * Whether the person may read the stewards' holdings.
     */
    public function readable(): bool
    {
        return $this->access->mayCall('listGivenRoles');
    }

    /**
     * Ask for the first page of holdings, the catalogue and the roles in the request's pool, once, where the
     * person may read them.
     */
    public function ask(): void
    {
        if ($this->asked) {
            return;
        }
        $this->asked = true;
        if ($this->readable()) {
            $this->holdings = $this->pool->listGivenRoles(null, null, null, self::PAGE_SIZE);
            $this->catalogue->askAll();
            $this->catalogue->askRoles();
        }
    }

    /**
     * The holdings of roles limited to an area, each with the words of what its role lets a steward do there,
     * and the roles a steward can be given; null where the person may not read them.
     *
     * @param  string  $areaId  The area.
     * @return array{holdings: list<GivenRole>, powers: array<string, string>, roles: list<Role>}|Refusal|null
     */
    public function of(string $areaId): array|Refusal|null
    {
        $this->ask();
        if ($this->holdings === null) {
            return null;
        }
        $roles = $this->roles();
        if ($roles instanceof Refusal || $roles === null) {
            return $roles;
        }
        $holdings = $this->holdingsOf($areaId);
        if ($holdings instanceof Refusal) {
            return $holdings;
        }

        return ['holdings' => $holdings] + $roles;
    }

    /**
     * Ask for the catalogue and the roles alone in the request's pool, where the person may read them, for a
     * page that offers the roles a steward can be given and lists no holding.
     */
    public function askRoles(): void
    {
        if ($this->readable()) {
            $this->catalogue->askAll();
            $this->catalogue->askRoles();
        }
    }

    /**
     * The roles a steward can be given, those that hold a permission a holding limited to an area can carry,
     * and the words of what each role lets a steward do in an area, by the role's id; null where the person
     * may not read them.
     *
     * @return array{powers: array<string, string>, roles: list<Role>}|Refusal|null
     */
    public function roles(): array|Refusal|null
    {
        if (! $this->readable()) {
            return null;
        }
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $permissions;
        }
        $roles = $this->catalogue->roles();
        if ($roles instanceof Refusal) {
            return $roles;
        }
        $grid = $this->catalogue->gridOf($permissions);
        $inArea = $grid->limitedTo(HoldingLimitType::Area->value);
        $powers = [];
        foreach ($roles as $role) {
            $powers[$role->id] = PowerWords::of($grid, array_values(array_intersect($role->permissions, $inArea)));
        }

        return [
            'powers' => $powers,
            'roles' => array_values(array_filter($roles, static fn (Role $role): bool => array_intersect($role->permissions, $inArea) !== [])),
        ];
    }

    /**
     * The holdings that count now limited to one area, up to {@see MOST_PAGES} pages of every holding.
     *
     * @param  string  $areaId  The area.
     * @return list<GivenRole>|Refusal
     */
    private function holdingsOf(string $areaId): array|Refusal
    {
        $found = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $page === 0 && $this->holdings !== null ? $this->holdings->answer() : $this->pool->listGivenRoles(null, null, $cursor, self::PAGE_SIZE)->answer();
            if ($list instanceof Refusal) {
                return $list;
            }
            foreach ($list->items as $holding) {
                if ($holding->limit !== null && $holding->limit->type === HoldingLimitType::Area && $holding->limit->recordId === $areaId) {
                    $found[] = $holding;
                }
            }
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $found;
    }
}
