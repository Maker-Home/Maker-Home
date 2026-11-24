{{--
    One membership (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-9, MEM-11). Its
    action leads, in the page's header: "End membership" for one that has not ended ($endable), assigned
    or paid for, the "are you sure" box of admin.memberships.endForm. $heldFor is why its renewal is on
    hold, a term refunded or voided, or null: then the hold is said under the header, with "Resume
    renewal" and the end box beside it in place of the header's. "Cancel membership" for one that renews
    ($cancelable), the box of admin.memberships.cancelForm; one canceled says when it ends, with "Keep
    membership" where $keepable. "Change plan" where $planChangeable, which leads to the plans and their
    review; a change of plan that waits says so, with "Cancel change" for one scheduled
    ($planChangeCancelable). "Give free months" always, the box of admin.memberships.giveFreeMonthsForm
    (PAY-73), drawn disabled with the server's sentence where it would refuse ($notGivable). Each is drawn
    disabled, with the kit's sentence, for a person who may not make the call it makes ($mayGive says so of
    Give free months, for its words). The summary
    (standing as the API derives it, the plan, paid through, the end) stands beside the details: who holds
    it, or for one that covers a household the household and who pays (R207); its dates; for a sponsored one
    (D309) Payment: Sponsored, and its reason and who assigned it, each only where the API shows it to the
    caller (SEC-10); why an admin ended it early, where one did. Where the API gives the plan's people, they follow, with the payer's own
    presses (portal.membership.people, MEM-2). Before them, the card of its free months
    (admin.memberships.freeMonthsCard), with Take back on a grant none of whose months is used.

    Every press acts in place (public/assets/parts.js): Cancel membership and End membership in the header,
    Keep membership, Resume renewal, Cancel change and the end beside a hold in the lines under it, each
    redraws the header, those lines, the summary, the details and the plan's people
    (ShowMembership::FROM_HEAD, ShowMembership::FROM_STATE), which all show the same membership, with its
    sentence as the notice. A refusal is drawn beside its press: in the box that was pressed, drawn open, or
    in its line. Each box keeps its "are you sure", and each press may ask the admin to confirm it is them.
    Change plan leads to the plans and their review, pages of their own. The plan's people redraw their own
    card (portal.membership.people). Give free months redraws the header and the card of free months
    (ShowMembership::FROM_GIVE), and Take back that card alone (ShowMembership::FROM_FREE_MONTHS). Each form that changes the membership carries its version tag as the page
    read it (App\Support\Admin\RecordTags).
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
    <div id="membershipHead" data-mh-part>
        <x-page-header :title="$membership->plan->name" :back="route('admin.people.show', ['personId' => $membership->person->id])" :back-label="$membership->person->name">
            <span class="{{ MembershipWords::standingBadge($membership->standing) }}">{{ MembershipWords::standing($membership->standing) }}</span>
            <x-slot:actions>
                @if ($planChangeable)
                    <x-permitted-action operation="changeMembershipPlan" :relationships="$relationships" label="Change plan" testid="changePlanLink">
                        <a class="btn btn-primary" href="{{ route('admin.memberships.plan', ['membershipId' => $membership->id]) }}" data-testid="changePlanLink">Change plan</a>
                    </x-permitted-action>
                @endif
                @if ($cancelable)
                    <x-permitted-action operation="cancelMembership" :relationships="$relationships" label="Cancel membership" testid="cancelForm">
                        @include('admin.memberships.cancelForm')
                    </x-permitted-action>
                @endif
                <x-permitted-action operation="giveFreeMonths" :when="$notGivable === null" label="Give free months" testid="giveFreeMonthsForm" :words="$mayGive ? $notGivable : \App\Support\Kit\NoPermission::WORDS">
                    @include('admin.memberships.giveFreeMonthsForm')
                </x-permitted-action>
                @if ($endable && $heldFor === null)
                    <x-permitted-action operation="endMembership" label="End membership" testid="endForm">
                        @include('admin.memberships.endForm', ['besideHold' => false])
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div id="membershipState" data-mh-part>
        @if ($membership->pendingPlanChange !== null)
            <div class="alert alert-info" role="status" data-testid="planChange">
                <p @class(['mb-0' => ! $planChangeCancelable]) data-testid="planChangeWords">{{ PlanChangeWords::waiting($membership->pendingPlanChange, false) }}</p>
                @include('admin.shared.formRefusal', ['form' => CancelPlanChange::FORM])
                @if ($planChangeCancelable)
                    <x-permitted-action operation="removeMembershipPlanChange" :relationships="$relationships" label="Cancel change" testid="cancelPlanChangeForm">
                        <form method="post" action="{{ route('admin.memberships.cancelPlanChange', ['membershipId' => $membership->id, 'planChangeId' => $membership->pendingPlanChange->id]) }}" data-testid="cancelPlanChangeForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_STATE }}">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary">Cancel change</button>
                        </form>
                    </x-permitted-action>
                @endif
            </div>
        @endif
        @if (MembershipChoices::isCanceled($membership))
            <div class="alert alert-info" role="status" data-testid="canceled">
                <p @class(['mb-0' => ! $keepable]) data-testid="canceledWords">Canceled: it ends on {{ MembershipWords::day($membership->endsOn) }}, and it is not charged again.</p>
                @include('admin.shared.formRefusal', ['form' => CancelMembership::FORM])
                @if ($keepable)
                    <x-permitted-action operation="reactivateMembership" :relationships="$relationships" label="Keep membership" testid="keepForm">
                        <form method="post" action="{{ route('admin.memberships.keep', ['membershipId' => $membership->id]) }}" data-testid="keepForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_STATE }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), CancelMembership::FORM, $membership->etag)" />
                            <button type="submit" class="btn btn-primary">Keep membership</button>
                        </form>
                    </x-permitted-action>
                @endif
            </div>
        @endif
        @if ($heldFor !== null)
            <div class="alert alert-warning" role="status" data-testid="renewalHold">
                <p data-testid="renewalHoldWords">{{ $heldFor === RenewalHoldReason::TermRefunded ? 'Renewal is on hold: the last term was refunded.' : 'Renewal is on hold: the last term was voided.' }}</p>
                @include('admin.shared.formRefusal', ['form' => ResumeRenewal::FORM])
                <div class="d-flex flex-wrap gap-2">
                    <x-permitted-action operation="resumeRenewal" label="Resume renewal" testid="resumeRenewalForm">
                        <form method="post" action="{{ route('admin.memberships.resumeRenewal', ['membershipId' => $membership->id]) }}" data-testid="resumeRenewalForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_STATE }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ResumeRenewal::FORM, $membership->etag)" />
                            <button type="submit" class="btn btn-primary">Resume renewal</button>
                        </form>
                    </x-permitted-action>
                    @if ($endable)
                        <x-permitted-action operation="endMembership" label="End membership" testid="endForm">
                            @include('admin.memberships.endForm', ['besideHold' => true])
                        </x-permitted-action>
                    @endif
                </div>
            </div>
        @endif
        @if ($membership->inChargeElsewhere)
            <div class="alert alert-info" role="status" data-testid="inChargeElsewhere">
                This membership's dates and standing are managed in the system you are importing from. Change them there.
            </div>
        @endif
    </div>
    <x-split>
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" part="membershipSummary" data-testid="summary">
                <dl class="mb-0">
                    <dt>Standing</dt><dd data-testid="standing">{{ MembershipWords::standing($membership->standing) }}</dd>
                    <dt>Plan</dt><dd><a href="{{ route('admin.plans.show', ['planId' => $membership->plan->id]) }}">{{ $membership->plan->name }}</a></dd>
                    <dt>Paid through</dt><dd>{{ MembershipWords::day($membership->paidThrough) }}</dd>
                    <dt>Ends</dt><dd class="mb-0" data-testid="endsOn">{{ MembershipWords::day($membership->endsOn, 'No end date') }}</dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="The membership" id="membershipTitle" part="membershipFacts" data-testid="membership">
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
    @include('admin.memberships.freeMonthsCard')
    <div id="membershipPeople" data-mh-part>
        @if ($planPeople !== null)
            @include('portal.membership.people', ['membership' => $membership, 'planPeople' => $planPeople])
        @endif
    </div>
</x-layouts.admin>
