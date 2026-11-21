<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\ShowPayments;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/memberships/{membershipId}/cancellation`: keep a canceled membership, until its last day
 * has passed (docs/design.md MEM-9, `reactivateMembership`). The form is on the membership's card of Billing
 * and on the home's card, and says which with its one field, so the browser goes back to the page it came from, which
 * says it renews again or shows the API's refusal. One not canceled is answered as it stands.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class ReactivateMembership
{
    /** The field that names the page the form is on: `home`, or Billing for anything else. */
    public const string FROM_FIELD = 'from';

    /** The value of {@see FROM_FIELD} for the home's card. */
    public const string FROM_HOME = 'home';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page to go back to.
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
     * @param  Request  $request  The form, with the page it is on.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $page = $this->urls->route(FormInput::filled($request, self::FROM_FIELD) === self::FROM_HOME ? 'portal.home' : 'portal.payments');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'reactivateMembership', ShowPayments::MEMBERSHIP_FORM, $page);
        }
        $kept = $this->api->reactivateMembership($membershipId, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'reactivateMembership', ShowPayments::MEMBERSHIP_FORM, $page, ['membershipId' => $membershipId]);
        }

        return $this->outcome->done($request, $page, 'Your membership is kept. It renews as before.');
    }
}
