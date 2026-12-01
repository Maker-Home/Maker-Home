<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeMembershipPlanRequest;
use App\ApiClient\ChangeMembershipPlanRequestRefundAmount;
use App\ApiClient\Omitted;
use App\ApiClient\PlanChangeState;
use App\ApiClient\PlanChangeTimeframe;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PlanChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/planChanges`: Confirm a change of a member's plan as its review showed
 * it (docs/design.md MEM-7, PAY-40, PAY-41, `changeMembershipPlan`), with the way a move down takes effect as the
 * admin chose it: at the end of the paid term, sent with that day, or now, sent with the refund the review
 * showed, which the API refuses where it has moved. The API asks an admin for a recent reauthentication, so the
 * first answer may draw the dialog that confirms it is you over the page, and its one answer sends the kept form
 * again. A move made now that ordered a refund goes to the refund's page, which says when it has gone back;
 * anything else goes back to the membership's page, which says the plan changes once the payer's card is
 * charged, the day it changes, or that it has changed. The form's key is sent once, so a second press makes it
 * once. Confirm sends what the review showed the change charges, nothing for a move down ({@see AmountShown}).
 * A refusal, `priceChanged` among them, goes back to the review, in the API's words, drawn again with the
 * figures as they now stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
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
     * @param  Request  $request  The form, with `planId`, `effectiveOn`, for a move down `takesEffect`, `atTermEnd`, `refundAmount` and `refundCurrency`, and its idempotency key.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $planId = FormInput::text($request, 'planId');
        $backTo = $planId === '' ? $this->urls->route('admin.memberships.plan', ['membershipId' => $membershipId, ...OpenedFrom::keptOrSent($request)]) : $this->urls->route('admin.memberships.review', ['membershipId' => $membershipId, 'planId' => $planId, ...OpenedFrom::keptOrSent($request)]);
        $way = PlanChangeTimeframe::tryFrom(FormInput::text($request, 'takesEffect'));
        $effectiveOn = FormInput::text($request, $way === PlanChangeTimeframe::TermEnd ? 'atTermEnd' : 'effectiveOn');
        $refund = $way === PlanChangeTimeframe::Now ? self::refundShown($request) : Omitted::Field;
        // What the review showed the change charges, sent as it is: the server charges it or refuses. A form
        // that carries none is drawn again from a fresh preview, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, PlanChangeWords::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeMembershipPlan', ShowReviewMembershipPlanChange::FORM, $backTo);
        }
        $changed = $this->api->changeMembershipPlan($membershipId, new ChangeMembershipPlanRequest($planId, $effectiveOn, $shown, $way ?? Omitted::Field, $refund), PaymentForms::keyOf($request, $this->keys), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeMembershipPlan', ShowReviewMembershipPlanChange::FORM, $backTo, ['membershipId' => $membershipId]);
        }
        if ($changed->refundOrderId !== null) {
            // The refund's page goes back to the membership.
            $order = OpenedFrom::on($request, $this->urls->route('admin.refundOrders.show', ['refundOrderId' => $changed->refundOrderId]), $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId], false));

            return $this->outcome->done($request, $order, PlanChangeWords::refunding($changed));
        }
        $done = $changed->state === PlanChangeState::Pending
            ? 'The payer\'s card is being charged. The plan changes to '.$changed->toPlan->name.' as soon as the payment goes through.'
            : PlanChangeWords::done($changed, false);

        return $this->outcome->done($request, $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId, ...OpenedFrom::keptOrSent($request)]), $done);
    }

    /**
     * The refund the review showed for a move made now, as the form carries it; omitted where the form carries
     * none that reads as an amount, which the API refuses as it would any change made now without it.
     *
     * @param  Request  $request  The form.
     */
    private static function refundShown(Request $request): ChangeMembershipPlanRequestRefundAmount|Omitted
    {
        $amount = FormInput::wholeNumberOf(FormInput::text($request, 'refundAmount'));
        $currency = FormInput::text($request, 'refundCurrency');

        return $amount === null || $currency === '' ? Omitted::Field : new ChangeMembershipPlanRequestRefundAmount($amount, $currency);
    }
}
