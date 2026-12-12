<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ListGivenRolesRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Http\Resources\Roles\GivenRoleList;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Permissions\GivenRoleView;
use App\Support\Refusal;

/**
 * List every admin with their roles (docs/design.md PRM-7, PRM-8): every holding that counts now, oldest
 * first, or, where asked, every holding in date that a certification its role needs stops, of one role if
 * asked. Each says what it lacks of what its role needs and when a needed certification due for renewal
 * stops counting, so the board and the system admins see who would stop and who has, so that powers nobody uses can be taken back. A role that is not in use holds
 * nothing to list. The list names no person, so only a caller who holds `system.role.view` for
 * everyone reaches it. A holding is read by its own permission, and its person is a reference,
 * given as every reference to a person is (SEC-10): to a caller not signed in, only the holdings of its
 * own person, kept before the page is cut.
 */
final readonly class ListGivenRoles
{
    /**
     * @param  RoleService  $roles  Finds the role asked for.
     * @param  RoleGrantService  $grants  The holdings.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantService $grants,
        private PersonMentions $mentions,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListGivenRolesRequest  $request  The role, if one, and the page.
     * @return GivenRoleList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListGivenRolesRequest $request): GivenRoleList|Refusal
    {
        $roleId = $request->roleId();
        $role = $roleId === null ? null : $this->roles->find($roleId);
        if ($roleId !== null && $role === null) {
            $none = Page::empty($request->page());

            return new GivenRoleList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $mentionGiven = $this->mentions->givenTo(Caller::of($request));
        $page = $this->grants->page($request->page(), $role, null, $mentionGiven, $request->status());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new GivenRoleList(array_map(static fn (GivenRoleView $view): GivenRole => GivenRole::of($view, $mentionGiven), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
