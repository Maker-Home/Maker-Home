<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RoleList as Roles;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of roles as it declares itself (docs/design.md ADM-1, PRM-3, listRoles, readRoleNeighbors): no
 * filter, no search and no order of its own, the oldest first, its page alone in its address. It draws no
 * bar. A role's page opened from it steps through it, its neighbors read from the server with nothing but
 * the role's id.
 */
final readonly class RoleList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.roles.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listRoles';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a role's neighbors.
     */
    public function __construct(
        private ApiClient $api,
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
            neighbors: self::class,
        );
    }

    /**
     * A page of the list.
     *
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(ListQuery $query): Roles|Refusal
    {
        return $this->api->listRoles($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a role's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The role's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readRoleNeighbors($recordId);
    }
}
