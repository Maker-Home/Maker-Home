<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/memberships/{membershipId}/cancellation`: cancel the membership (docs/design.md MEM-9,
 * `cancelMembership`). The payer is asked no reauthentication. Back to Billing, whose membership card says the
 * day it ends, as the API answers it, or which shows the API's refusal at the top. A membership canceled already is
 * answered as it stands, so the same press made twice is one.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class CancelMembership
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
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $page = $this->urls->route('portal.payments');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelMembership', ShowPayments::MEMBERSHIP_FORM, $page);
        }
        $canceled = $this->api->cancelMembership($membershipId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelMembership', ShowPayments::MEMBERSHIP_FORM, $page, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $page, 'Your membership is canceled. It ends on '.MembershipWords::day($canceled->endsOn).', and you will not be charged again.');
    }
}
