{{--
    One membership (App\Http\Controllers\Admin\Memberships\ShowMembership, MEM-6, MEM-11). Its action
    leads, in the page's header: $mayEnd offers "End it early" for an assigned membership, an "are you
    sure" box (<x-confirm-action>) holding the reason and the last day, which asks for a recent proof when
    it is sent; after a refusal the box is drawn open with the API's words and what was typed. The summary
    (standing as the API derives it, the plan, paid through, the end) stands beside the details: who holds
    it, or for one that covers a household the household and who pays (R207); its dates; why an admin
    assigned it and why one ended it early, where one did, and who assigned it, each only where the API
    shows it to the caller (SEC-10).
--}}
@use('App\Http\Controllers\Admin\Memberships\EndMembership')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\Words')
@php
    $endRefused = $faults->refusalFor(EndMembership::FORM) !== null;
@endphp
<x-layouts.admin title="Membership">
    <x-page-header :title="$membership->plan->name" :back="route('admin.people.show', ['personId' => $membership->person->id])" :back-label="$membership->person->name">
        <span class="{{ MembershipWords::standingBadge($membership->standing) }}">{{ MembershipWords::standing($membership->standing) }}</span>
        @if ($mayEnd)
            <x-slot:actions>
                <x-confirm-action id="endMembership" testid="endForm" label="End it early" title="End this membership early?" confirm="End the membership"
                                  :action="route('admin.memberships.end', ['membershipId' => $membership->id])" :open="$endRefused">
                    @include('admin.shared.formRefusal', ['form' => EndMembership::FORM])
                    <p class="text-secondary">You can move the end date earlier, never later. If a membership was assigned by mistake, end it here and assign a new one. You may be asked to confirm it is you.</p>
                    @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Why', 'type' => 'textarea', 'required' => true, 'hint' => 'Only admins read it.', 'value' => ''])
                    @include('admin.shared.field', ['form' => EndMembership::FORM, 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Its last day', 'type' => 'date', 'hint' => 'Leave empty to end it now. Yesterday is then its last day.', 'value' => ''])
                </x-confirm-action>
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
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
                    <dd class="col-6 col-md-8" data-testid="household"><a href="{{ route('admin.memberships.index', ['householdId' => $membership->householdId]) }}">A household</a></dd>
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
                @if ($membership->assignment !== null)
                    <dt class="col-6 col-md-4">Assigned as</dt><dd class="col-6 col-md-8" data-testid="assignmentKind">{{ Words::of($membership->assignment->kind) }}</dd>
                    @if ($membership->assignment->reason !== null)
                        <dt class="col-6 col-md-4">Why</dt><dd class="col-6 col-md-8" data-testid="assignmentReason">{{ $membership->assignment->reason }}</dd>
                    @endif
                    @if ($membership->assignment->assignedByPersonId !== null)
                        <dt class="col-6 col-md-4">Assigned by</dt><dd class="col-6 col-md-8"><a href="{{ route('admin.people.show', ['personId' => $membership->assignment->assignedByPersonId]) }}">Who assigned it</a></dd>
                    @endif
                    @if ($membership->assignment->endReason !== null)
                        <dt class="col-6 col-md-4">Why it was ended</dt><dd class="col-6 col-md-8" data-testid="endReason">{{ $membership->assignment->endReason }}</dd>
                    @endif
                @endif
                @if ($membership->lastBroughtAt !== null)
                    <dt class="col-6 col-md-4">Last imported</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt"><x-moment :at="$membership->lastBroughtAt" /></dd>
                @elseif ($membership->inChargeElsewhere)
                    <dt class="col-6 col-md-4">Last imported</dt><dd class="col-6 col-md-8" data-testid="lastBroughtAt">Not yet</dd>
                @endif
                <dt class="col-6 col-md-4">Last changed</dt><dd class="col-6 col-md-8 mb-0"><x-moment :at="$membership->updatedAt" /></dd>
            </dl>
        </x-card>
    </x-split>
</x-layouts.admin>
