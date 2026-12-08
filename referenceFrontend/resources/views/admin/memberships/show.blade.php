{{--
    One membership's page (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-9, MEM-11, ADM-1,
    D317), under the record head (<x-record-head>, the part #membershipHead) with no Save, since a membership
    has no field of its own. No list holds memberships, so the head's left is Back alone ($steps): to the
    page it was opened from, or to the membership's person, by name. Its title is the plan's name, and its
    line the standing as the API derives it, in its tone.

    The head's More holds the membership's acts, each drawn disabled with the kit's sentence for a person who
    may not make the call it makes, and left out where the membership's state rules it out: Cancel membership
    for one charged again at its next term ($cancelable, the box of admin.memberships.cancelForm); Keep membership for one
    canceled ($keepable); Cancel change for a change of plan scheduled ($planChangeCancelable); Resume renewal
    where its renewal is on hold ($heldFor, the box of admin.memberships.resumeRenewalForm); Give free months always (the box of
    admin.memberships.giveFreeMonthsForm, PAY-73), drawn disabled with the server's sentence where it would
    refuse ($notGivable, and $mayGive for its words); and End membership for one that has not ended ($endable,
    the box of admin.memberships.endForm). Switch plan, which leads to the plans and their review, pages of
    their own, stands where Save would ($planChangeable). Keep membership and Cancel change
    ask nothing first, as before: each is a form of its own in More. Each form that changes the membership
    carries its version tag as the page read it (App\Support\Admin\RecordTags), and Give free months its
    idempotency key ($giveKey).

    Every press acts in place (public/assets/parts.js) and comes back to the page as it was opened: each act
    of More redraws the head, the lines under it, the summary, the details and the plan's people
    (ShowMembership::FROM_HEAD), Give free months the head, the lines and the card of free months
    (ShowMembership::FROM_GIVE), with its sentence as the notice. A refusal is drawn in the box that was
    pressed, opened again; for a press with no box, or whose box is not drawn ($boxDrawn), it is drawn in the
    lines under the head as the page's notice, so it is said in the shell's place for notices.

    Under the head, the lines (#membershipState): a change of plan that waits, a cancellation, a hold on
    renewal, and that the import source manages its dates. Then three sections the head links to: the
    membership, with its summary (standing, the plan, paid through, the end) beside the details: who holds
    it, or for one that covers a household the household and who pays (R207); its dates; for a sponsored one
    (D309) Payment: Sponsored, and its reason and who assigned it, each only where the API shows it to the
    caller (SEC-10); why an admin ended it early, where one did. Its free months
    (admin.memberships.freeMonthsCard), with Take back on a grant none of whose months is used, which
    redraws that card alone (ShowMembership::FROM_FREE_MONTHS). And, where the API gives them, the plan's
    people, with the payer's own presses (portal.membership.people, MEM-2), which redraw their own card.
--}}
@use('App\ApiClient\RenewalHoldReason')
@use('App\Http\Controllers\Admin\Memberships\CancelMembership')
@use('App\Http\Controllers\Admin\Memberships\CancelPlanChange')
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
@use('App\Http\Controllers\Admin\Memberships\GiveFreeMonths')
@use('App\Http\Controllers\Admin\Memberships\ReactivateMembership')
@use('App\Http\Controllers\Admin\Memberships\ShowMembership')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Portal\MembershipChoices')
@use('App\Support\Portal\PlanChangeWords')
@php
    $tone = MembershipWords::standingTone($membership->standing);
    $sections = ['membershipSection' => 'Membership', 'membershipFreeMonthsSection' => 'Free months'];
    if ($planPeople !== null) {
        $sections['membershipPeopleSection'] = 'People on the plan';
    }
@endphp
<x-layouts.admin :title="$membership->plan->name.': membership'">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$membership->plan->name" :steps="$steps" part="membershipHead" :tone="$tone" :sections="$sections">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="membershipStanding">{{ MembershipWords::standing($membership->standing) }}</x-status>
        </x-slot:line>
        <x-slot:actions>
            @if ($cancelable)
                <x-permitted-action item operation="cancelMembership" :relationships="$relationships" label="Cancel membership" testid="cancelForm">
                    @include('admin.memberships.cancelForm')
                </x-permitted-action>
            @endif
            @if ($keepable)
                <x-permitted-action item operation="reactivateMembership" :relationships="$relationships" label="Keep membership" testid="keepForm">
                    <form method="post" action="{{ route('admin.memberships.keep', ['membershipId' => $membership->id, ...$kept]) }}" data-testid="keepForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD }}">
                        @csrf
                        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                        <x-record-tag :etag="RecordTags::forForm(request(), ReactivateMembership::FORM, $membership->etag)" />
                        <x-dropdown.item>Keep membership</x-dropdown.item>
                    </form>
                </x-permitted-action>
            @endif
            @if ($membership->pendingPlanChange !== null && $planChangeCancelable)
                <x-permitted-action item operation="removeMembershipPlanChange" :relationships="$relationships" label="Cancel change" testid="cancelPlanChangeForm">
                    <form method="post" action="{{ route('admin.memberships.cancelPlanChange', ['membershipId' => $membership->id, 'planChangeId' => $membership->pendingPlanChange->id, ...$kept]) }}" data-testid="cancelPlanChangeForm" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowMembership::FROM_HEAD }}">
                        @csrf
                        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                        <x-dropdown.item>Cancel change</x-dropdown.item>
                    </form>
                </x-permitted-action>
            @endif
            @if ($heldFor !== null)
                <x-permitted-action item operation="resumeRenewal" label="Resume renewal" testid="resumeRenewalForm">
                    @include('admin.memberships.resumeRenewalForm')
                </x-permitted-action>
            @endif
            <x-permitted-action item operation="giveFreeMonths" :when="$notGivable === null" label="Give free months" testid="giveFreeMonthsForm" :words="$mayGive ? $notGivable : \App\Support\Kit\NoPermission::WORDS">
                @include('admin.memberships.giveFreeMonthsForm')
            </x-permitted-action>
            @if ($endable)
                <x-dropdown.divider />
                <x-permitted-action item operation="endMembership" label="End membership" testid="endForm">
                    @include('admin.memberships.endForm')
                </x-permitted-action>
            @endif
        </x-slot:actions>
        @if ($planChangeable)
            <x-slot:act>
                <x-permitted-action operation="changeMembershipPlan" :relationships="$relationships" label="Switch plan" testid="changePlanLink" small>
                    <x-button small variant="primary" :href="route('admin.memberships.plan', ['membershipId' => $membership->id, ...$kept])" testid="changePlanLink">Switch plan</x-button>
                </x-permitted-action>
            </x-slot:act>
        @endif
    </x-record-head>
    <div class="mh-record">
        <div id="membershipState" data-mh-part>
            @include('admin.shared.formRefusal', ['form' => ReactivateMembership::FORM, 'asNotice' => true])
            @include('admin.shared.formRefusal', ['form' => CancelPlanChange::FORM, 'asNotice' => true])
            @foreach ($boxDrawn as $boxForm => $drawn)
                @unless ($drawn)
                    @include('admin.shared.formRefusal', ['form' => $boxForm, 'asNotice' => true])
                @endunless
            @endforeach
            @if ($membership->pendingPlanChange !== null)
                <x-alert tone="info" data-testid="planChange">
                    <p class="mb-0" data-testid="planChangeWords">{{ PlanChangeWords::waiting($membership->pendingPlanChange, false) }}</p>
                </x-alert>
            @endif
            @if (MembershipChoices::isCanceled($membership))
                <x-alert tone="info" data-testid="canceled">
                    <p class="mb-0" data-testid="canceledWords">Canceled: it ends on {{ MembershipWords::day($membership->endsOn) }}, and it is not charged again.@if ($keepable) Keep membership is in More.@endif</p>
                </x-alert>
            @endif
            @if ($heldFor !== null)
                <x-alert tone="warning" data-testid="renewalHold">
                    <p class="mb-0" data-testid="renewalHoldWords">{{ $heldFor === RenewalHoldReason::TermRefunded ? 'Renewal is on hold: the last term was refunded.' : 'Renewal is on hold: the last term was voided.' }} Resume renewal is in More.</p>
                </x-alert>
            @endif
            @if ($membership->inChargeElsewhere)
                <x-alert tone="info" data-testid="inChargeElsewhere">
                    This membership's dates and standing are managed in the system you are importing from. Change them there.
                </x-alert>
            @endif
        </div>
        <x-record-section id="membershipSection" title="Membership" testid="sectionMembership">
        <x-slot:side>
            <x-card title="Summary" id="summaryTitle" part="membershipSummary" data-testid="summary" :level="3">
                <dl class="mb-0">
                    <dt>Standing</dt><dd data-testid="standing">{{ MembershipWords::standing($membership->standing) }}</dd>
                    <dt>Plan</dt><dd><a href="{{ route('admin.plans.show', ['planId' => $membership->plan->id]) }}">{{ $membership->plan->name }}</a></dd>
                    <dt>Paid through</dt><dd>{{ MembershipWords::paidThrough($membership) }}</dd>
                    @if (\App\Support\Portal\MembershipChoices::firstTermWaits($membership))
                        <dd class="text-secondary small" data-testid="firstTermStarts">Pending: the membership starts when {{ $membership->firstTermStartsAfterCourse?->name ?? 'the course' }} is completed{{ $membership->firstTermStartsBy === null ? '' : ', or on '.MembershipWords::day($membership->firstTermStartsBy) }}.</dd>
                    @endif
                    <dt>Ends</dt><dd class="mb-0" data-testid="endsOn">{{ MembershipWords::day($membership->endsOn, 'No end date') }}</dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="The membership" id="membershipTitle" part="membershipFacts" data-testid="membership" :level="3">
            <dl class="row mb-0">
                @if ($membership->householdId !== null)
                    <dt class="col-6 col-md-4">Covers</dt>
                    <dd class="col-6 col-md-8" data-testid="household">A household</dd>
                    <dt class="col-6 col-md-4">Paid for by</dt>
                    <dd class="col-6 col-md-8" data-testid="holder"><x-person-link :person="$membership->person" /></dd>
                @else
                    <dt class="col-6 col-md-4">Person</dt>
                    <dd class="col-6 col-md-8" data-testid="holder"><x-person-link :person="$membership->person" /></dd>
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
        </x-record-section>
        <x-record-section id="membershipFreeMonthsSection" title="Free months" testid="sectionFreeMonths">
            @include('admin.memberships.freeMonthsCard')
        </x-record-section>
        <div id="membershipPeople" data-mh-part>
            @if ($planPeople !== null)
                <x-record-section id="membershipPeopleSection" title="People on the plan" testid="sectionPeople">
                    @include('portal.membership.people', ['membership' => $membership, 'planPeople' => $planPeople])
                </x-record-section>
            @endif
        </div>
    </div>
</x-layouts.admin>
