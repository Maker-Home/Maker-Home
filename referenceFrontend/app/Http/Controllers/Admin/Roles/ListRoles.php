<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles`: the roles, a page at a time by the API's cursor (docs/design.md PRM-3, ADM-1), drawn from
 * what the list declares ({@see RoleList}): its address is read by the list's reader, which keeps its page. Each role has a count for each area of the permissions it holds there of those a role can be
 * given, "65 of 71", and the badge All for a role with All permissions; its name leads to its page with the
 * list's address, so the page steps through the list. Making a role and giving one are offered to a holder of
 * the global admin permission alone, which both operations ask (PRM-7).
 */
final readonly class ListRoles
{
    /** The page's title, and where Back leads from a role's page not opened from the list. */
    public const string TITLE = 'Roles';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  RoleList  $roles  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  PermissionCatalogue  $catalogue  The grid each role's counts are of.
     */
    public function __construct(
        private CurrentPerson $access,
        private RoleList $roles,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $responses,
        private Factory $views,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $list = $this->lists->named(RoleList::ROUTE, RoleList::OPERATION);
        // A field the list does not read is left in the address and read as nothing, as the list always read it.
        $query = ListReader::read($list, $request->query->all());
        $roles = $this->roles->page($query);
        if ($roles instanceof Refusal) {
            return $this->responses->refusedPage($roles, 'listRoles', self::TITLE);
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', self::TITLE);
        }

        return new Response($this->views->make('admin.roles.index', [
            'roles' => $roles,
            'grid' => $grid,
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}
