{{--
    One holding (App\Http\Controllers\Admin\Services\ShowHolding, SVC-4, SVC-8): $holding as readServiceHolding
    answers it: who holds it and who pays, the service and how often it is charged, its unit with a link to the
    unit's page, where it stands, the day it began, its last paid day, what comes next, and whether its first
    term was given without charge and why. A holding that still runs offers End where $mayEnd; one that has
    ended or expired with its unit not yet emptied offers "It is empty" where $mayEmpty, which sends $emptyKey
    once. Each "are you sure" is <x-confirm-action>.
--}}
@use('App\Http\Controllers\Admin\Services\ConfirmUnitEmpty')
@use('App\Http\Controllers\Admin\Services\EndHolding')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
<x-layouts.admin :title="$holding->serviceName" width="reading">
    <x-page-header :title="$holding->serviceName" :back="route('admin.services.holdings')" back-label="Who holds what" />
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => EndHolding::FORM])
    @include('admin.shared.formRefusal', ['form' => ConfirmUnitEmpty::FORM])
    <x-card title="Assigned to {{ $holding->holder->name }}" id="holdingTitle" testid="holding">
        <dl class="row mb-0">
            <dt class="col-5">Assigned to</dt>
            <dd class="col-7"><a href="{{ route('admin.people.show', ['personId' => $holding->holder->id]) }}">{{ $holding->holder->name }}</a></dd>
            @if ($holding->payer !== null && $holding->payer->id !== $holding->holder->id)
                <dt class="col-5">Paid for by</dt>
                <dd class="col-7"><a href="{{ route('admin.people.show', ['personId' => $holding->payer->id]) }}">{{ $holding->payer->name }}</a></dd>
            @endif
            <dt class="col-5">Charged</dt>
            <dd class="col-7">{{ ServiceWords::term($holding->term) }}</dd>
            @if ($holding->unit !== null)
                <dt class="col-5">Unit</dt>
                <dd class="col-7"><a href="{{ route('admin.services.unit', ['serviceUnitId' => $holding->unit->id]) }}" data-testid="holdingUnit">{{ ServiceWords::unit($holding->unit) }}</a></dd>
            @endif
            <dt class="col-5">Status</dt>
            <dd class="col-7" data-testid="holdingState"><span class="badge {{ ServiceWords::stateBadge($holding->state) }}">{{ ServiceWords::state($holding->state) }}</span></dd>
            <dt class="col-5">Began</dt>
            <dd class="col-7">{{ MembershipWords::day($holding->startedOn) }}</dd>
            <dt class="col-5">Paid through</dt>
            <dd class="col-7">{{ MembershipWords::day($holding->paidThrough) }}</dd>
            <dt class="col-5">Next</dt>
            <dd class="col-7" data-testid="holdingNext">{{ ServiceWords::next($holding) }}</dd>
            @if ($holding->assignedWithoutCharge)
                <dt class="col-5">Given without charge</dt>
                <dd class="col-7" data-testid="holdingReason">{{ $holding->assignmentReason ?? 'Yes' }}</dd>
            @endif
            @if ($holding->unitReleasedAt !== null)
                <dt class="col-5">Unit emptied</dt>
                <dd class="col-7"><x-moment :at="$holding->unitReleasedAt" /></dd>
            @endif
        </dl>
        <div class="d-flex flex-wrap gap-2 mt-3">
            @if ($mayEnd && ServiceWords::mayEnd($holding))
                <x-confirm-action id="endHolding" testid="endHolding" label="End it" title="End {{ $holding->serviceName }} for {{ $holding->holder->name }}?" confirm="End it" method="put"
                                  :action="route('admin.services.holding.end', ['serviceHoldingId' => $holding->id])">
                    <p class="mb-0">It is not charged again and runs until {{ MembershipWords::day($holding->paidThrough, 'its first payment is made') }}. Nothing is refunded.@if ($holding->unit !== null) The unit stays theirs until someone confirms it is empty.@endif</p>
                </x-confirm-action>
            @endif
            @if ($mayEmpty && ServiceWords::waitsToBeEmptied($holding))
                <x-confirm-action id="confirmEmpty" testid="confirmEmpty" label="Unit is empty" title="Is unit {{ $holding->unit->number }} empty?" tone="primary" confirm="It is empty"
                                  :action="route('admin.services.unit.empty', ['serviceUnitId' => $holding->unit->id])">
                    <x-slot:fields>
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emptyKey }}">
                        <input type="hidden" name="{{ ConfirmUnitEmpty::FROM_HOLDING }}" value="{{ $holding->id }}">
                    </x-slot:fields>
                    <p class="mb-0">Whatever was in it was cleared. It is free from now on, and this holding ends.</p>
                </x-confirm-action>
            @endif
        </div>
    </x-card>
</x-layouts.admin>
