{{--
    One recurring item, a page under the record head with no field of its own
    (App\Http\Controllers\Admin\Store\ShowRecurringItem, SVC-4, SVC-8, POR-20, PAY-18, ADM-1, D317): $holding
    as readRecurringItem answers it.

    Under its head (<x-record-head>, the part #recurringHead), which stays in view: the way back and stepping
    ($steps), the item's name and the holder's, with its status beside it in its tone, and no Save. Its one main
    act stands where Save would: End, or Stop for a donation, while it still runs, working where the item says
    the person may end it ($holding->yours->mayEnd) and drawn disabled where not; or, once it has ended or
    expired with its unit not yet emptied, "Unit is empty", which sends $emptyKey once, drawn disabled, with the
    kit's sentence, where the person may not confirm a unit empty. Each is an "are you sure" box
    (<x-confirm-action>) carrying the version tag of what it changes (App\Support\Admin\RecordTags): End the
    holding's, and "Unit is empty" the unit's as its own read gives it ($unitTag; null where that read was not
    made or refused). Each acts in place (public/assets/parts.js), redrawing the head and the facts
    (ShowRecurringItem::WHOLE), with the sentence as the notice, and a refusal of either is said as the page's
    notice. Every address of the page that comes back to it keeps where it was opened from ($kept).

    Its one section, Recurring item: whose it is and who pays, its amount and term, its unit with a link to the
    unit's page, its status, the day it began, its paid-through day, what comes next, and whether its first term
    was given without charge and why. Its Amount reads Included while it is included, and a line under the facts
    names what it is included with, or, once it is in grace or expired, that it is no longer included and until
    when it is kept (IncludedWords::adminLine).
--}}
@use('App\Http\Controllers\Admin\Store\ConfirmUnitEmpty')
@use('App\Http\Controllers\Admin\Store\EndRecurringItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\StoreWords')
@php
    $verb = $holding->item->donation ? 'Stop' : 'End';
    $title = $holding->item->name.': '.$holding->holder->name;
    $tone = ItemWords::stateTone($holding->state);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="recurringHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="recurringHeadState">{{ ItemWords::state($holding->state) }}</x-status>
        </x-slot:line>
        @if (ItemWords::mayEnd($holding))
            <x-slot:act>
                <x-permitted-action :when="$holding->yours?->mayEnd ?? false" :label="$verb" testid="endRecurring" small>
                    <x-confirm-action id="endRecurring" testid="endRecurring" :label="$verb" title="{{ $verb }} {{ $holding->item->name }} for {{ $holding->holder->name }}?" :confirm="$verb" method="put" small
                                      :action="route('admin.store.recurring.end', ['recurringItemId' => $holding->id, ...$kept])" :target="\App\Http\Controllers\Admin\Store\ShowRecurringItem::WHOLE"
                                      :etag="RecordTags::forForm(request(), EndRecurringItem::FORM, $holding->etag)">
                        @if ($holding->item->donation)
                            <p class="mb-0">It ends now and is not charged again.</p>
                        @else
                            <p class="mb-0">It is not charged again and runs until {{ MembershipWords::day($holding->paidThrough, 'its first payment is made') }}. Nothing is refunded.@if ($holding->unit !== null) The unit stays theirs until someone confirms it is empty.@endif</p>
                        @endif
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:act>
        @elseif (ItemWords::waitsToBeEmptied($holding))
            <x-slot:act>
                <x-permitted-action operation="confirmUnitEmpty" label="Unit is empty" testid="confirmEmpty" small>
                    <x-confirm-action id="confirmEmpty" testid="confirmEmpty" label="Unit is empty" title="Is unit {{ $holding->unit->number }} empty?" tone="primary" confirm="It is empty" small
                                      :action="route('admin.store.unit.empty', ['itemUnitId' => $holding->unit->id, ...$kept])" :target="\App\Http\Controllers\Admin\Store\ShowRecurringItem::WHOLE"
                                      :etag="RecordTags::forForm(request(), ConfirmUnitEmpty::FORM, $unitTag)">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emptyKey }}">
                            <input type="hidden" name="{{ ConfirmUnitEmpty::FROM_HOLDING }}" value="{{ $holding->id }}">
                        </x-slot:fields>
                        <p class="mb-0">It is free from now on.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:act>
        @endif
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => EndRecurringItem::FORM, 'asNotice' => true])
        @include('admin.shared.formRefusal', ['form' => ConfirmUnitEmpty::FORM, 'asNotice' => true])
        <div id="recurringFacts" data-mh-part>
            <x-record-section id="recurringSection" title="Recurring item" card testid="recurringItem">
                <dl class="row mb-0">
                    <dt class="col-5">Holder</dt>
                    <dd class="col-7"><x-person-link :id="$holding->holder->id" :name="$holding->holder->name" /></dd>
                    @if ($holding->payer !== null && $holding->payer->id !== $holding->holder->id)
                        <dt class="col-5">Paid for by</dt>
                        <dd class="col-7"><x-person-link :id="$holding->payer->id" :name="$holding->payer->name" /></dd>
                    @endif
                    <dt class="col-5">Amount</dt>
                    <dd class="col-7" data-testid="recurringAmount">{{ IncludedWords::amount($holding) }}</dd>
                    <dt class="col-5">Term</dt>
                    <dd class="col-7">{{ StoreWords::recurringTerm($holding->term) }}</dd>
                    @if ($holding->unit !== null)
                        <dt class="col-5">Unit</dt>
                        <dd class="col-7"><a href="{{ route('admin.store.unit', ['itemUnitId' => $holding->unit->id]) }}" data-testid="recurringUnit">{{ ItemWords::unit($holding->unit) }}</a></dd>
                    @endif
                    <dt class="col-5">Status</dt>
                    <dd class="col-7" data-testid="recurringState"><x-status :tone="ItemWords::stateTone($holding->state)">{{ ItemWords::state($holding->state) }}</x-status></dd>
                    <dt class="col-5">Started</dt>
                    <dd class="col-7">{{ MembershipWords::day($holding->startedOn) }}</dd>
                    <dt class="col-5">Paid through</dt>
                    <dd class="col-7">{{ MembershipWords::day($holding->paidThrough) }}</dd>
                    <dt class="col-5">Next</dt>
                    <dd class="col-7" data-testid="recurringNext">{{ ItemWords::next($holding) }}</dd>
                    @if ($holding->assignedWithoutCharge)
                        <dt class="col-5">Given without charge</dt>
                        <dd class="col-7" data-testid="recurringReason">{{ $holding->assignmentReason ?? 'Yes' }}</dd>
                    @endif
                    @if ($holding->unitReleasedAt !== null)
                        <dt class="col-5">Unit emptied</dt>
                        <dd class="col-7"><x-moment :at="$holding->unitReleasedAt" /></dd>
                    @endif
                </dl>
                @if (IncludedWords::adminLine($holding) !== null)
                    <p class="text-secondary mt-2 mb-0" data-testid="recurringIncluded">{{ IncludedWords::adminLine($holding) }}</p>
                @endif
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
