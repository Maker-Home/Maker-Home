{{--
    Review a change of a member's plan (App\Http\Controllers\Admin\Memberships\ShowReviewMembershipPlanChange,
    MEM-7, PAY-39, PAY-41): for a move up or a plan of the same price, what the payer is charged today with its
    two lines, each with its days and rate, and the next renewal. For a move down, its two lines and the two ways
    it can go, one chosen before Confirm: "At the end of the paid term ([day]), no refund", or now with what goes
    back to the payment method that paid and what stays as the payer's credit, each as the preview answers it,
    with a sentence under them. A change the API holds for the end of the present term, as it does while a free
    month covers that term, says the day it takes effect and that nothing is due now, with no line, no amount and
    no choice of way, and is sent to take effect then. The way now is disabled where it would refund and the admin may not refund
    payments ($nowDisabled). The form carries the refund the preview showed, which the API checks again, and
    the membership's version tag as the page read it (App\Support\Admin\RecordTags).
    Confirm sends it with $changeKey once, and may ask the admin to confirm it is them;
    Cancel leads back with nothing done. Where the API refuses the change, its words stand in place of the
    review and there is no Confirm. The refusal of a press is drawn at the top. The review is a step of the
    change, which may charge the payer, so Confirm is a page of its own (data-mh-page), never sent in place.
--}}
@use('App\Http\Controllers\Admin\Memberships\ShowReviewMembershipPlanChange')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\PlanChangeWords')
<x-layouts.admin :title="ShowReviewMembershipPlanChange::TITLE" width="reading">
    <x-page-header :title="ShowReviewMembershipPlanChange::TITLE" :back="route('admin.memberships.plan', ['membershipId' => $membership->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" back-label="Change plan" />
    @include('admin.shared.formRefusal', ['form' => ShowReviewMembershipPlanChange::FORM])
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
    @else
        <x-card title="{{ $preview->fromPlan->name }} to {{ $preview->toPlan->name }}" id="reviewTitle" testid="planReview">
            @if (PlanChangeWords::waitsForTermEnd($preview))
                <p class="h3" data-testid="reviewDue">{{ PlanChangeWords::takesEffectOn($preview) }}</p>
            @else
                @if (! PlanChangeWords::isDown($preview))
                    <p class="h3" data-testid="reviewDue">{{ PlanChangeWords::dueNow($preview, false) }}</p>
                @endif
                <ul class="list-unstyled mb-2" data-testid="reviewLines">
                    @foreach ($preview->price->lines as $line)
                        <li class="d-flex justify-content-between gap-2"><span>{{ $line->words }}</span><span>{{ MembershipWords::money($line->total) }}</span></li>
                    @endforeach
                </ul>
                <p class="fw-bold d-flex justify-content-between"><span>Total, tax included</span><span data-testid="reviewTotal">{{ MembershipWords::money($preview->price->total) }}</span></p>
                <x-feature::billing.credit-off :credit="$preview->creditApplied" :due="$preview->amountDue" testid="review" />
                @if (PlanChangeWords::isDown($preview))
                    <p class="text-secondary">This is a move to a lower-priced plan. Choose when it takes effect.</p>
                @else
                    @if ($preview->amountDue->amount > 0)
                        <p class="text-secondary">Charged to the payer's saved card. The plan changes as soon as the payment goes through.</p>
                    @endif
                    <p data-testid="reviewRenewal">{{ PlanChangeWords::renewal($preview) }}</p>
                @endif
            @endif
            <p class="text-secondary">The payer is not asked. You may be asked to confirm it is you.</p>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" action="{{ route('admin.memberships.changePlan', ['membershipId' => $membership->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())]) }}" data-testid="confirmPlanForm" data-mh-page>
                    @csrf
                    @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ShowReviewMembershipPlanChange::FORM, $membership->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $changeKey }}">
                    <input type="hidden" name="planId" value="{{ $planId }}">
                    <input type="hidden" name="effectiveOn" value="{{ $preview->effectiveOn }}">
                    <input type="hidden" name="{{ PlanChangeWords::SHOWN }}" value="{{ PlanChangeWords::shownTotal($preview) }}">
                    @if (PlanChangeWords::waitsForTermEnd($preview))
                        <input type="hidden" name="takesEffect" value="termEnd">
                        <input type="hidden" name="atTermEnd" value="{{ $preview->atTermEnd }}">
                    @elseif (PlanChangeWords::isDown($preview))
                        <input type="hidden" name="atTermEnd" value="{{ $preview->atTermEnd }}">
                        <x-choices class="mb-3" data-testid="reviewWays" name="takesEffect" id="reviewTakesEffect" label="When does it take effect?" required stacked :hide-label="false" value="termEnd"
                                   :choices="['termEnd' => PlanChangeWords::atTermEnd($preview), 'now' => PlanChangeWords::now($preview)]" :disabled-choices="$nowDisabled ? ['now'] : []" testid="review"
                                   :hint="$nowDisabled ? 'You do not have permission to refund payments.' : PlanChangeWords::nowNote($preview)" />
                        @if ($preview->now !== null)
                            <input type="hidden" name="refundAmount" value="{{ $preview->now->refundAmount->amount }}">
                            <input type="hidden" name="refundCurrency" value="{{ $preview->now->refundAmount->currency }}">
                        @endif
                    @endif
                    <x-button variant="primary">Confirm</x-button>
                </form>
                <x-button variant="link" :href="route('admin.memberships.show', ['membershipId' => $membership->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" testid="reviewCancel">Cancel</x-button>
            </div>
        </x-card>
    @endif
</x-layouts.admin>
