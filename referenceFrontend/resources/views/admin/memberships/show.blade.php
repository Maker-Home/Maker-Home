{{--
    One membership (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-9, MEM-11). Its
    action leads, in the page's header: $mayEnd offers "End membership" for one that has not ended,
    assigned or paid for, the "are you sure" box of admin.memberships.endForm. $heldFor is why its
    renewal is on hold, a term refunded or voided, or null: then the hold is said under the header, with
    "Resume renewal" where $mayResume and the end box beside it in place of the header's. $mayCancel offers
    "Cancel membership" for one that renews, the box of admin.memberships.cancelForm; one canceled says when it
    ends, with "Keep membership" where $mayKeep. $mayChangePlan offers "Change plan", which leads to the plans
    and their review; a change of plan that waits says so, with "Cancel change" for one scheduled where
    $mayCancelPlanChange. The summary
    (standing as the API derives it, the plan, paid through, the end) stands beside the details: who holds
    it, or for one that covers a household the household and who pays (R207); its dates; for a sponsored one
    (D309) Payment: Sponsored, and its reason and who assigned it, each only where the API shows it to the
    caller (SEC-10); why an admin ended it early, where one did. Where the API gives the plan's people, they follow, with the payer's own
    presses (portal.membership.people, MEM-2).
--}}
@use('App\ApiClient\RenewalHoldReason')
@use('App\Http\Controllers\Admin\Memberships\CancelMembership')
@use('App\Http\Controllers\Admin\Memberships\CancelPlanChange')
@use('App\Support\Portal\PlanChangeWords')
@use('App\Http\Controllers\Admin\Memberships\ResumeRenewal')
@use('App\Support\Portal\MembershipChoices')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\Words')
<x-layouts.admin title="Membership">
    <x-page-header :title="$membership->plan->name" :back="route('admin.people.show', ['personId' => $membership->person->id])" :back-label="$membership->person->name">
        <span class="{{ MembershipWords::standingBadge($membership->standing) }}">{{ MembershipWords::standing($membership->standing) }}</span>
        @if (($mayEnd && $heldFor === null) || $mayCancel || $mayChangePlan)
            <x-slot:actions>
                @if ($mayChangePlan)
                    <a class="btn btn-primary" href="{{ route('admin.memberships.plan', ['membershipId' => $membership->id]) }}" data-testid="changePlanLink">Change plan</a>
                @endif
                @if ($mayCancel)
                    @include('admin.memberships.cancelForm')
                @endif
                @if ($mayEnd && $heldFor === null)
                    @include('admin.memberships.endForm')
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @if ($membership->pendingPlanChange !== null)
        <div class="alert alert-info" role="status" data-testid="planChange">
            <p @class(['mb-0' => ! $mayCancelPlanChange]) data-testid="planChangeWords">{{ PlanChangeWords::waiting($membership->pendingPlanChange, false) }}</p>
            @include('admin.shared.formRefusal', ['form' => CancelPlanChange::FORM])
            @if ($mayCancelPlanChange)
                <form method="post" action="{{ route('admin.memberships.cancelPlanChange', ['membershipId' => $membership->id, 'planChangeId' => $membership->pendingPlanChange->id]) }}" data-testid="cancelPlanChangeForm">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary">Cancel change</button>
                </form>
            @endif
        </div>
    @endif
    @if (MembershipChoices::isCanceled($membership))
        <div class="alert alert-info" role="status" data-testid="canceled">
            <p @class(['mb-0' => ! $mayKeep]) data-testid="canceledWords">Canceled: it ends on {{ MembershipWords::day($membership->endsOn) }}, and it is not charged again.</p>
            @include('admin.shared.formRefusal', ['form' => CancelMembership::FORM])
            @if ($mayKeep)
                <form method="post" action="{{ route('admin.memberships.keep', ['membershipId' => $membership->id]) }}" data-testid="keepForm">
                    @csrf
                    <button type="submit" class="btn btn-primary">Keep membership</button>
                </form>
            @endif
        </div>
    @endif
    @if ($heldFor !== null)
        <div class="alert alert-warning" role="status" data-testid="renewalHold">
            <p @class(['mb-0' => ! $mayResume && ! $mayEnd]) data-testid="renewalHoldWords">{{ $heldFor === RenewalHoldReason::TermRefunded ? 'Renewal is on hold: the last term was refunded.' : 'Renewal is on hold: the last term was voided.' }}</p>
            @include('admin.shared.formRefusal', ['form' => ResumeRenewal::FORM])
            @if ($mayResume || $mayEnd)
                <div class="d-flex flex-wrap gap-2">
                    @if ($mayResume)
                        <form method="post" action="{{ route('admin.memberships.resumeRenewal', ['membershipId' => $membership->id]) }}" data-testid="resumeRenewalForm">
                            @csrf
                            <button type="submit" class="btn btn-primary">Resume renewal</button>
                        </form>
                    @endif
                    @if ($mayEnd)
                        @include('admin.memberships.endForm')
                    @endif
                </div>
            @endif
        </div>
    @endif
    @if ($membership->inChargeElsewhere)
        <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
            This membership's dates and standing are managed in the system you are importing from. Change them there.
        </div>
    @endif
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" data-testid="summary">
                <dl class="mb-0">
                    <dt>Standing</dt><dd data-testid="standing">{{ MembershipWords::standing($membership->standing) }}</dd>
                    <dt>Plan</dt><dd><a href="{{ route('admin.plans.show', ['planId' => $membership->plan->id]) }}">{{ $membership->plan->name }}</a></dd>
                    <dt>Paid through</dt><dd>{{ MembershipWords::day($membership->paidThrough) }}</dd>
                    <dt>Ends</dt><dd class="mb-0" data-testid="endsOn">{{ MembershipWords::day($membership->endsOn, 'No end date') }}</dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="The membership" id="membershipTitle" data-testid="membership">
            <dl class="row mb-0">
                @if ($membership->householdId !== null)
                    <dt class="col-6 col-md-4">Covers</dt>
                    <dd class="col-6 col-md-8" data-testid="household">A household</dd>
                    <dt class="col-6 col-md-4">Paid for by</dt>
                    <dd class="col-6 col-md-8" data-testid="holder"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></dd>
                @else
                    <dt class="col-6 col-md-4">Person</dt>
                    <dd class="col-6 col-md-8" data-testid="holder"><a href="{{ route('admin.people.show', ['personId' => $membership->person->id]) }}">{{ $membership->person->name }}</a></dd>
                @endif
                <dt class="col-6 col-md-4">Started</dt><dd class="col-6 col-md-8">{{ MembershipWords::day($membership->startedOn, 'Not yet') }}</dd>
                @if ($membership->canceledAt !== null)
                    <dt class="col-6 col-md-4">Canceled</dt><dd class="col-6 col-md-8"><x-moment :at="$membership->canceledAt" /></dd>
                @endif
                @if ($membership->assignedWithoutCharge)
                    <dt class="col-6 col-md-4">Payment</dt><dd class="col-6 col-md-8" data-testid="payment">Sponsored</dd>
                @endif
                @if ($membership->assignment !== null)
                    @if ($membership->assignment->reason !== null)
                        <dt class="col-6 col-md-4">Reason</dt><dd class="col-6 col-md-8" data-testid="assignmentReason">{{ $membership->assignment->reason }}</dd>
                    @endif
                    @if ($membership->assignment->assignedByPersonId !== null)
                        <dt class="col-6 col-md-4">Assigned by</dt><dd class="col-6 col-md-8"><a href="{{ route('admin.people.show', ['personId' => $membership->assignment->assignedByPersonId]) }}">Who assigned it</a></dd>
                    @endif
                @endif
                @if ($membership->endReason !== null)
                    <dt class="col-6 col-md-4">Reason for ending</dt><dd class="col-6 col-md-8" data-testid="endReason">{{ $membership->endReason }}</dd>
                @endif
                @if ($membership->lastBroughtAt !== null)
                    <dt class="col-6 col-md-4">Last imported</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt"><x-moment :at="$membership->lastBroughtAt" /></dd>
                @elseif ($membership->inChargeElsewhere)
                    <dt class="col-6 col-md-4">Last imported</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt">Not yet</dd>
                @endif
                <dt class="col-6 col-md-4">Last updated</dt><dd class="col-6 col-md-8 mb-0"><x-moment :at="$membership->updatedAt" /></dd>
            </dl>
        </x-card>
    </x-split>
    @if ($planPeople !== null)
        @include('portal.membership.people', ['membership' => $membership, 'planPeople' => $planPeople])
    @endif
</x-layouts.admin>
