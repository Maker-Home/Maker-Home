<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Services\Memberships\FreeMonthGrantResources;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the free months given to a membership (docs/design.md PAY-73), the newest first: how many, why, how
 * many renewals have used, when each was given and taken back, and, to a caller who sees the member's admin
 * facts, who did each. Its payer and its holder read their own; who else may is the permission function's.
 */
final readonly class ListFreeMonthGrants
{
    /**
     * @param  FreeMonthGrantResources  $resources  The grants, paged.
     */
    public function __construct(private FreeMonthGrantResources $resources) {}

    /**
     * One page of the grants.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Membership  $membershipId  The membership the path named.
     * @return Page<FreeMonthGrant>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Membership $membershipId): Page|Refusal
    {
        return $this->resources->page($membershipId, $request->page());
    }
}
