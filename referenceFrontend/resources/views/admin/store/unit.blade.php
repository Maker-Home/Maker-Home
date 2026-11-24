{{--
    One unit and who holds it (App\Http\Controllers\Admin\Store\ShowUnit, SVC-12, W-24): $read is the unit
    with its holding and whether that holding is paid through today, as readItemUnit answers it. It names
    the unit's number, where it is and whether it is free, held or retired, and for a held one the holder, the
    item, whether it is paid and where the holding stands, with a link to the holding. It offers Edit, Delete
    for a unit nobody holds, and "It is empty" for a unit whose holding has ended or expired, which sends
    $emptyKey once, each drawn disabled, with the kit's sentence, for a person who may not make
    the call it makes. Each "are you sure" is <x-confirm-action>, carrying the unit's version tag as it was read
    (App\Support\Admin\RecordTags). Each acts in place (public/assets/parts.js):
    Edit's save and "It is empty" redraw the header and the unit's card (ShowUnit::UNIT), with the sentence
    as the notice; Delete goes to the item's page, since the unit is gone. A refusal of either box is drawn
    in the card, over its buttons.
--}}
@use('App\Http\Controllers\Admin\Store\ConfirmUnitEmpty')
@use('App\Http\Controllers\Admin\Store\RetireUnit')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
@php
    $unit = $read->unit;
    $holding = $read->holding;
    $title = 'Unit '.$unit->number;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <div id="unitHead" data-mh-part>
        <x-page-header :title="$title" :back="route('admin.store.show', ['itemId' => $unit->itemId])" back-label="Item">
            @if ($unit->retiredAt === null)
                <x-slot:actions>
                    <x-permitted-action operation="changeItemUnit" label="Edit" testid="changeUnit">
                        <a class="btn btn-outline-primary" href="{{ route('admin.store.unit.edit', ['itemUnitId' => $unit->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Store\ShowUnit::UNIT }}" data-testid="changeUnit">Edit</a>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-card title="Unit {{ $unit->number }}" id="unitTitle" part="unitFacts" testid="unit">
        <dl class="row mb-0">
            <dt class="col-5">Location</dt>
            <dd class="col-7">{{ $unit->location }}</dd>
            <dt class="col-5">Status</dt>
            <dd class="col-7" data-testid="unitState">{{ ItemWords::unitState($unit) }}</dd>
            @if ($holding !== null)
                <dt class="col-5">Assigned to</dt>
                <dd class="col-7" data-testid="unitHolder"><a href="{{ route('admin.people.show', ['personId' => $holding->holder->id]) }}">{{ $holding->holder->name }}</a></dd>
                <dt class="col-5">Item</dt>
                <dd class="col-7"><a href="{{ route('admin.store.recurring', ['recurringItemId' => $holding->id]) }}" data-testid="unitRecurring">{{ $holding->item->name }}</a>, {{ ItemWords::state($holding->state) }}</dd>
                <dt class="col-5">Paid</dt>
                <dd class="col-7" data-testid="unitPaid">{{ $read->paid ? 'Yes, through '.MembershipWords::day($holding->paidThrough) : 'No' }}</dd>
            @elseif ($unit->held)
                <dt class="col-5">Assigned to</dt>
                <dd class="col-7">You cannot see who has it.</dd>
            @endif
        </dl>
        @include('admin.shared.formRefusal', ['form' => RetireUnit::FORM])
        @include('admin.shared.formRefusal', ['form' => ConfirmUnitEmpty::FORM])
        <div class="d-flex flex-wrap gap-2 mt-3">
            @if ($holding !== null && ItemWords::waitsToBeEmptied($holding))
                <x-permitted-action operation="confirmUnitEmpty" label="It is empty" testid="confirmEmpty">
                    <x-confirm-action id="confirmEmpty" testid="confirmEmpty" label="It is empty" title="Is unit {{ $unit->number }} empty?" tone="primary" confirm="It is empty"
                                      :action="route('admin.store.unit.empty', ['itemUnitId' => $unit->id])" :target="\App\Http\Controllers\Admin\Store\ShowUnit::UNIT"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), ConfirmUnitEmpty::FORM, $read->etag)">
                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emptyKey }}"></x-slot:fields>
                        <p class="mb-0">It is free from now on.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            @if ($unit->retiredAt === null && ! $unit->held)
                <x-permitted-action operation="retireItemUnit" label="Delete" testid="retireUnit">
                    <x-confirm-action id="retireUnit" testid="retireUnit" label="Delete" title="Delete unit {{ $unit->number }}?" confirm="Delete it" method="delete"
                                      :action="route('admin.store.unit.retire', ['itemUnitId' => $unit->id])" :target="\App\Http\Controllers\Admin\Store\ShowUnit::UNIT"
                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), RetireUnit::FORM, $read->etag)">
                        <p class="mb-0">It can no longer be assigned. Its number can be given to another unit.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </div>
    </x-card>
</x-layouts.admin>
