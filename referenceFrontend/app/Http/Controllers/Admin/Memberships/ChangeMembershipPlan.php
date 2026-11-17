<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeMembershipPlanRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PlanChangeState;
use App\ApiClient\PlanChangeTimeframe;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/memberships/{membershipId}/planChanges`: Confirm a change of a member's plan as its review showed
 * it (docs/design.md MEM-7, PAY-40, PAY-41, `changeMembershipPlan`), with the way a move down takes effect as the
 * admin chose it: at the end of the paid term, sent with that day, or now. The API asks an admin for a recent
 * reauthentication, so the first answer may draw the dialog that confirms it is you over the page, and its one
 * answer sends the kept form again. Back to the membership's page, which says the plan changes once the payer's
 * card is charged, the day it changes, or that it has changed. The form's key is sent once, so a second press
 * makes it once. A refusal goes back to the review, in the API's words.
 */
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
     * @param  Request  $request  The form, with `planId`, `effectiveOn`, for a move down `takesEffect` and `atTermEnd`, and its idempotency key.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): RedirectResponse
    {
        $planId = FormInput::text($request, 'planId');
        $backTo = $planId === '' ? $this->urls->route('admin.memberships.plan', ['membershipId' => $membershipId]) : $this->urls->route('admin.memberships.review', ['membershipId' => $membershipId, 'planId' => $planId]);
        $way = PlanChangeTimeframe::tryFrom(FormInput::text($request, 'takesEffect'));
        $effectiveOn = FormInput::text($request, $way === PlanChangeTimeframe::TermEnd ? 'atTermEnd' : 'effectiveOn');
        $changed = $this->api->changeMembershipPlan($membershipId, new ChangeMembershipPlanRequest($planId, $effectiveOn, $way ?? Omitted::Field), PaymentForms::keyOf($request, $this->keys));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeMembershipPlan', ShowReviewMembershipPlanChange::FORM, $backTo, ['membershipId' => $membershipId]);
        }
        $done = $changed->state === PlanChangeState::Pending
            ? 'The payer\'s card is being charged. The plan changes to '.$changed->toPlan->name.' as soon as the payment goes through.'
            : PlanChangeWords::done($changed, false);

        return $this->outcome->done($request, $this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]), $done);
    }
}
