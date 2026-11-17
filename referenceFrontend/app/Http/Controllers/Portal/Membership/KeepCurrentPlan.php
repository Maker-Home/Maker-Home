<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/memberships/{membershipId}/planChanges/{planChangeId}`: Keep current plan, removing a change
 * scheduled for the next billing day (docs/design.md MEM-7, `removeMembershipPlanChange`). Back to Manage
 * membership, which says the plan stays, or shows the API's refusal at the top. A change removed already is
 * answered as it stands, so the same press made twice is one.
 */
final readonly class KeepCurrentPlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  Manage membership.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $membershipId  The membership's id, from the path.
     * @param  string  $planChangeId  The change's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $planChangeId): RedirectResponse
    {
        $page = $this->urls->route('portal.membership');
        $kept = $this->api->removeMembershipPlanChange($membershipId, $planChangeId);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'removeMembershipPlanChange', ShowMembership::FORM, $page, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $page, 'Your plan stays '.$kept->plan->name.'.');
    }
}
