<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MembershipWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/memberships/{membershipId}/cancellation`: cancel the membership (docs/design.md MEM-9,
 * `cancelMembership`). The payer is asked no reauthentication. Back to Manage membership, which says the day it
 * ends, as the API answers it, or shows the API's refusal at the top. A membership canceled already is
 * answered as it stands, so the same press made twice is one.
 */
final readonly class CancelMembership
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
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $page = $this->urls->route('portal.membership');
        $canceled = $this->api->cancelMembership($membershipId);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelMembership', ShowMembership::FORM, $page, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $page, 'Your membership is canceled. It ends on '.MembershipWords::day($canceled->endsOn).', and you will not be charged again.');
    }
}
