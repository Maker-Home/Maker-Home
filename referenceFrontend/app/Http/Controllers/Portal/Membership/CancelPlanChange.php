<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/planChanges/{planChangeId}/remove`: Cancel change, on the membership's
 * card of Billing, removing the change of plan that waits on the member's own membership (docs/design.md MEM-7,
 * `removeMembershipPlanChange`). Nothing is charged or given back. Back to Billing, which says the plan stays,
 * or shows the API's refusal in the card. A change removed already is answered as it stands, so the same press
 * made twice is one. The operation takes no version tag, so the form sends none.
 */
final readonly class CancelPlanChange
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  Billing.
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
        $page = $this->urls->route('portal.payments');
        $kept = $this->api->removeMembershipPlanChange($membershipId, $planChangeId);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'removeMembershipPlanChange', ShowPayments::MEMBERSHIP_FORM, $page, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $page, 'The plan stays '.$kept->plan->name.'.');
    }
}
