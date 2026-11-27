<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeMembershipPlanRequest;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PlanChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/memberships/{membershipId}/planChanges`: Confirm a change of plan as its review showed it
 * (docs/design.md MEM-7, PAY-40, D306, `changeMembershipPlan`). The payer is asked no reauthentication. A change
 * charged today goes on to the page that waits for the payment and says what came of it
 * ({@see ShowPlanChangeCharge}); one that charged nothing goes back to Billing, which says so. The
 * form's key is sent once, so a second press makes it once. Confirm sends what the review showed the change
 * charges ({@see AmountShown}); where the server refuses it `priceChanged`, the review is drawn again from a
 * fresh preview with the server's words at the top. A refusal goes back to the review, in the API's words.
 * The press goes with the version tag of the membership the review was drawn from ({@see RecordTags}).
 */
#[AnswersWith(PageReason::Payment)]
final readonly class ChangeMembershipPlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The pages.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `planId`, `effectiveOn` and its idempotency key.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $planId = FormInput::text($request, 'planId');
        $backTo = $planId === '' ? $this->urls->route('portal.membership.changePlan') : $this->urls->route('portal.membership.review', ['planId' => $planId]);
        // What the review showed the change charges, sent as it is: the server charges it or refuses. A form
        // that carries none is drawn again from a fresh preview, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, PlanChangeWords::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeMembershipPlan', ShowReviewPlanChange::FORM, $backTo);
        }
        $changed = $this->api->changeMembershipPlan($membershipId, new ChangeMembershipPlanRequest($planId, FormInput::text($request, 'effectiveOn'), $shown), PaymentForms::keyOf($request, $this->keys), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeMembershipPlan', ShowReviewPlanChange::FORM, $backTo, ['membershipId' => $membershipId]);
        }
        if ($changed->state === PlanChangeState::Pending && $changed->chargeId !== null) {
            return new RedirectResponse($this->urls->route('portal.membership.planCharge', ['chargeId' => $changed->chargeId], false), 303);
        }

        return $this->outcome->done($request, $this->urls->route('portal.payments'), PlanChangeWords::done($changed));
    }
}
