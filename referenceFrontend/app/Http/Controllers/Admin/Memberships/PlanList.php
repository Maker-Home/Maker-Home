<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;
use App\ApiClient\PlanList as PlanPage;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListQuery;
use App\Support\Admin\Lists\NeighborsRead;

/**
 * The list of plans as it declares itself (docs/design.md ADM-1, MEM-3, listPlans, readPlanNeighbors): no
 * filter, no search and no order of its own, the oldest first, its page alone in its address. It draws no
 * bar. A plan's page opened from it steps through it, its neighbors read from the server with nothing but
 * the plan's id; the server gives each caller the plans the list gives them.
 */
final readonly class PlanList implements NeighborsRead
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.plans.index';

    /** The operation that answers the list. */
    public const string OPERATION = 'listPlans';

    /**
     * @param  ApiClient  $api  The API.
     * @param  ApiPool  $pool  The request's reads sent together, for the read of a plan's neighbors.
     */
    public function __construct(
        private ApiClient $api,
        private ApiPool $pool,
    ) {}

    /**
     * The list's declaration, which MembershipsAdminServiceProvider registers.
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
    public function page(ListQuery $query): PlanPage|Refusal
    {
        return $this->api->listPlans($query->get(ListDeclaration::CURSOR), returnTotalSize: true);
    }

    /**
     * Ask for a plan's neighbors in the list, which takes no filter.
     *
     * @param  string  $recordId  The plan's id.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return PendingCall<ListNeighbors>
     */
    #[\Override]
    public function askNeighbors(string $recordId, ListQuery $query): PendingCall
    {
        return $this->pool->readPlanNeighbors($recordId);
    }
}
