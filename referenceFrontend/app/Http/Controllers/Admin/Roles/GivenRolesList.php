<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\GivenRoleList;
use App\ApiClient\GivenRoleStatus;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of who has which role as it declares itself (docs/design.md ADM-1, listGivenRoles): the role
 * and the status, each shown from the start; a role's page leads here with the role set. It has no search,
 * no orders, no built-in views, no report and no stepping, since the operation takes none of them. It asks
 * the API for a page of the list with the query as the list's reader kept it.
 */
final readonly class GivenRolesList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.roles.holdings';

    /** The operation that answers the list. */
    public const string OPERATION = 'listGivenRoles';

    /** The address's field of the role. */
    public const string ROLE = 'roleId';

    /** The address's field of the status. */
    public const string STATUS = 'status';

    /** What each status says. */
    public const array STATUSES = ['counting' => 'Active', 'stopped' => 'Stopped'];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which AdminRolesServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::record(self::ROLE, 'Role', RoleChoices::class)->shownFromStart(),
                ListFilter::choice(self::STATUS, 'Status', self::STATUSES)->shownFromStart(),
            ],
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): GivenRoleList|Refusal
    {
        return $this->pool->listGivenRoles(
            roleId: $query->get(self::ROLE),
            status: GivenRoleStatus::tryFrom($query->get(self::STATUS) ?? ''),
            cursor: $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        )->answer();
    }
}
