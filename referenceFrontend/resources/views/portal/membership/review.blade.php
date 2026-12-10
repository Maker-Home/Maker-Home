{{--
    Review a change of plan (App\Http\Controllers\Portal\Membership\ShowReviewPlanChange): from the plan the
    member is on to $preview's, a move up or a plan of the same price, what is charged today with the credit and
    the charge that make it up, each with its days and rate; then the next renewal. A change the API holds for
    the end of the present term, as it does while a free month covers that term, says the day it takes effect
    and that nothing is due now, with no line and no amount. A member makes no move down: the API refuses its
    preview, and its words stand in place of the review.
    Confirm sends the change as shown, with $changeKey once; Cancel leads back to Change plan with nothing done.
    Where the API refuses the change, its words stand in place of the review and there is no Confirm. The refusal
    of a press is drawn at the top. Works with script off.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowReviewPlanChange')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\PlanChangeWords')
<x-layouts.portal :title="ShowReviewPlanChange::TITLE" width="reading">
    <x-page-header :title="ShowReviewPlanChange::TITLE" :back="route('portal.membership.changePlan')" back-label="Change plan" />
    @if ($faults->refusalFor(ShowReviewPlanChange::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowReviewPlanChange::FORM)" />
    @endif
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
        <x-button variant="link" :href="route('portal.membership.changePlan')">Back to Change plan</x-button>
    @else
        <x-card title="{{ $preview->fromPlan->name }} to {{ $preview->toPlan->name }}" id="reviewTitle" testid="planReview">
            @if (PlanChangeWords::waitsForTermEnd($preview))
                <p class="h3" data-testid="reviewDue">{{ PlanChangeWords::takesEffectOn($preview) }}</p>
            @else
                <p class="h3" data-testid="reviewDue">{{ PlanChangeWords::dueNow($preview) }}</p>
                <ul class="list-unstyled mb-2" data-testid="reviewLines">
                    @foreach ($preview->price->lines as $line)
                        <li class="d-flex justify-content-between gap-2"><span>{{ $line->words }}</span><span>{{ MembershipWords::money($line->total) }}</span></li>
                    @endforeach
                </ul>
                <p class="fw-bold d-flex justify-content-between"><span>Total, tax included</span><span data-testid="reviewTotal">{{ MembershipWords::money($preview->price->total) }}</span></p>
                <x-feature::billing.credit-off :credit="$preview->creditApplied" :due="$preview->amountDue" testid="review" />
                @if ($preview->amountDue->amount > 0)
                    <p class="text-secondary">Charged to your saved card. Your plan changes as soon as the payment goes through.</p>
                @endif
                <p data-testid="reviewRenewal">{{ PlanChangeWords::renewal($preview) }}</p>
            @endif
            <div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" action="{{ route('portal.membership.confirmPlan', ['membershipId' => $membership->id]) }}" data-testid="confirmPlanForm" data-mh-page>
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Membership\ShowReviewPlanChange::FORM, $membership->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $changeKey }}">
                    <input type="hidden" name="planId" value="{{ $planId }}">
                    <input type="hidden" name="effectiveOn" value="{{ $preview->effectiveOn }}">
                    <input type="hidden" name="{{ PlanChangeWords::SHOWN }}" value="{{ PlanChangeWords::shownTotal($preview) }}">
                    <x-button variant="primary">Confirm</x-button>
                </form>
                <x-button variant="link" :href="route('portal.membership.changePlan')" testid="reviewCancel">Cancel</x-button>
            </div>
        </x-card>
    @endif
</x-layouts.portal>
