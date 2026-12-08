{{--
    The membership's card on the member's Billing page (App\Http\Controllers\Portal\Payments\ShowPayments): the
    membership told, with its standing in plain words, its plan and its last paid day or the day it ends, or, for
    a first term that waits for the course its plan names, when it starts (MEM-24), and
    how many free months it has left, where it has any, as the server works them out, with what they do on
    its plan's term and, on a yearly plan, the day it renews as the server gives it ($freeMonths, PAY-73). One that
    renews offers "Switch plan" while it is paid up and no change waits, drawn disabled with "Once your first term
    has started" while its first term waits, and "Cancel membership", a link to the
    page that says what canceling means; a change of plan that waits says so, and one scheduled offers "Cancel
    change", a confirm that removes it, drawn disabled for a person the membership is not theirs to change; one
    canceled says when it ends and offers "Keep membership"; one whose first term is unpaid offers no button of its
    own, since its invoice is paid from To pay on the same page; a sponsored one offers nothing; one that lapsed or
    ended offers "Join again"; with none, "Become a member". A record the API refused ($membershipRefused) says so
    in the card. Keep membership and Cancel change act in place (public/assets/parts.js): each redraws the card,
    with its refusal, and What you owe, which says when a canceled membership ends (ShowPayments::MEMBERSHIP).
--}}
@use('App\Http\Controllers\Portal\Membership\ReactivateMembership')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\MembershipChoices')
@use('App\Support\Portal\PlanChangeWords')
<x-card title="Your membership" id="membershipTitle" part="membershipCard" testid="membership">
    @if ($faults->refusalFor(\App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM) !== null)
        <div data-testid="membershipRefused"><x-refusal :refusal="$faults->refusalFor(\App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM)" /></div>
    @endif
    @if ($membershipRefused !== null)
        <x-refusal :refusal="$membershipRefused" />
    @else
        <p data-testid="membershipStanding">{{ $standing }}</p>
        @if ($membership === null)
            <x-button variant="primary" :href="route('join')" testid="membershipJoin">Become a member</x-button>
        @else
            <dl class="row mb-3">
                <dt class="col-5">Plan</dt>
                <dd class="col-7" data-testid="membershipPlan">{{ $membership->plan->name }}</dd>
                @if ($membership->endsOn !== null)
                    <dt class="col-5">Ends on</dt>
                    <dd class="col-7" data-testid="membershipEndsOn">{{ MembershipWords::day($membership->endsOn) }}</dd>
                @elseif ($membership->paidThrough !== null)
                    <dt class="col-5">Paid through</dt>
                    <dd class="col-7" data-testid="membershipPaidThrough">{{ MembershipWords::day($membership->paidThrough) }}</dd>
                @elseif (MembershipChoices::firstTermWaits($membership))
                    <dt class="col-5">First term</dt>
                    <dd class="col-7" data-testid="membershipFirstTerm">{{ MembershipWords::firstTermStarts($membership) }}</dd>
                @endif
            </dl>
            @if ($freeMonths !== null)
                <p data-testid="membershipFreeMonths">{{ $freeMonths }}</p>
            @endif
            @if (MembershipChoices::mayJoinAgain($membership))
                <x-button variant="primary" :href="route('join')" testid="membershipJoin">Join again</x-button>
            @elseif (MembershipChoices::isCanceled($membership))
                <p data-testid="membershipCanceled">Your membership is canceled. It ends on {{ MembershipWords::day($membership->endsOn) }}, and you will not be charged again.</p>
                <form method="post" action="{{ route('portal.membership.keep', ['membershipId' => $membership->id]) }}" data-testid="keepMembershipForm" data-mh-target="{{ \App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP }}">
                    @csrf
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP_FORM, $membership->etag)" />
                    @method('DELETE')
                    <input type="hidden" name="{{ ReactivateMembership::FROM_FIELD }}" value="payments">
                    <x-button variant="primary">Keep membership</x-button>
                </form>
            @elseif ($membership->inChargeElsewhere)
                <p class="text-secondary mb-0" data-testid="membershipElsewhere">Your membership is still managed in the old member system, so it cannot be changed here yet.</p>
            @elseif (MembershipChoices::firstTermUnpaid($membership))
                {{-- Its invoice is paid from To pay, on this page. --}}
            @elseif (MembershipChoices::mayCancel($membership))
                @if ($membership->pendingPlanChange !== null)
                    <p data-testid="membershipPlanChange">{{ PlanChangeWords::waiting($membership->pendingPlanChange) }}</p>
                @endif
                <div class="d-flex flex-wrap gap-2">
                    @if ($membership->pendingPlanChange?->state === \App\ApiClient\PlanChangeState::Scheduled)
                        <x-permitted-action :when="$ownMembership" label="Cancel change" testid="cancelPlanChange">
                            <x-confirm-action id="cancelPlanChange" testid="cancelPlanChange" label="Cancel change" title="Cancel change?" confirm="Cancel change" tone="primary" level="3"
                                              :action="route('portal.membership.cancelPlanChange', ['membershipId' => $membership->id, 'planChangeId' => $membership->pendingPlanChange->id])"
                                              :target="\App\Http\Controllers\Portal\Payments\ShowPayments::MEMBERSHIP" />
                        </x-permitted-action>
                    @endif
                    @if (MembershipChoices::firstTermWaits($membership))
                        <x-permitted-action :when="false" label="Switch plan" testid="changePlanLink" words="Once your first term has started" />
                    @elseif (MembershipChoices::mayChangePlan($membership))
                        <x-button variant="primary" :href="route('portal.membership.changePlan')" testid="changePlanLink">Switch plan</x-button>
                    @endif
                    <x-button variant="danger" :href="route('portal.membership.cancelPage')" testid="cancelMembershipLink">Cancel membership</x-button>
                </div>
            @endif
        @endif
    @endif
</x-card>
