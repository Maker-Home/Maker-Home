{{--
    Review a change of a member's plan (App\Http\Controllers\Admin\Memberships\ShowReviewMembershipPlanChange,
    MEM-7, PAY-39): the figures the member would see, what the payer is charged today with its two lines, each
    with its days and rate, or the day the plan changes and that nothing is charged today; then the next renewal.
    Confirm sends it with $changeKey once, and may ask the admin to confirm it is them; Cancel leads back with
    nothing done. Where the API refuses the change, its words stand in place of the review and there is no
    Confirm. The refusal of a press is drawn at the top.
--}}
@use('App\Http\Controllers\Admin\Memberships\ShowReviewMembershipPlanChange')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\PlanChangeWords')
<x-layouts.admin :title="ShowReviewMembershipPlanChange::TITLE" width="reading">
    <x-page-header :title="ShowReviewMembershipPlanChange::TITLE" :back="route('admin.memberships.plan', ['membershipId' => $membership->id])" back-label="Change plan" />
    @include('admin.shared.formRefusal', ['form' => ShowReviewMembershipPlanChange::FORM])
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
    @else
        <x-card title="{{ $preview->fromPlan->name }} to {{ $preview->toPlan->name }}" id="reviewTitle" testid="planReview">
            <p class="h3" data-testid="reviewDue">{{ PlanChangeWords::dueNow($preview, false) }}</p>
            @if ($preview->price !== null)
                <ul class="list-unstyled mb-2" data-testid="reviewLines">
                    @foreach ($preview->price->lines as $line)
                        <li class="d-flex justify-content-between gap-2"><span>{{ $line->words }}</span><span>{{ MembershipWords::money($line->total) }}</span></li>
                    @endforeach
                </ul>
                <p class="fw-bold d-flex justify-content-between"><span>Total, tax included</span><span data-testid="reviewTotal">{{ MembershipWords::money($preview->price->total) }}</span></p>
                <p class="text-secondary">Charged to the payer's saved card. The plan changes as soon as the payment goes through, and the billing day stays the same.</p>
            @endif
            <p data-testid="reviewRenewal">{{ PlanChangeWords::renewal($preview) }}</p>
            <p class="text-secondary">The payer is not asked. You may be asked to confirm it is you.</p>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" action="{{ route('admin.memberships.changePlan', ['membershipId' => $membership->id]) }}" data-testid="confirmPlanForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $changeKey }}">
                    <input type="hidden" name="planId" value="{{ $planId }}">
                    <input type="hidden" name="effectiveOn" value="{{ $preview->effectiveOn }}">
                    <button type="submit" class="btn btn-primary">Confirm</button>
                </form>
                <a class="btn btn-link" href="{{ route('admin.memberships.show', ['membershipId' => $membership->id]) }}" data-testid="reviewCancel">Cancel</a>
            </div>
        </x-card>
    @endif
</x-layouts.admin>
