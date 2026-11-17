<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/planChanges/{planChangeId}/remove`: Cancel change, removing the move
 * down scheduled for the end of the paid term (docs/design.md MEM-7, PAY-41, `removeMembershipPlanChange`). Back
 * to the membership's page, which says the plan stays, or shows the API's refusal there. A change removed
 * already is answered as it stands, so the same press made twice is one.
 */
final readonly class CancelPlanChange
{
    /** The form's name on the membership's page. */
    public const string FORM = 'cancelPlanChange';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The membership's page.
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
        $backTo = $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]);
        $kept = $this->api->removeMembershipPlanChange($membershipId, $planChangeId);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'removeMembershipPlanChange', self::FORM, $backTo, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $backTo, 'The plan stays '.$kept->plan->name.'.');
    }
}
