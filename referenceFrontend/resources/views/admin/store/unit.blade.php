{{--
    One unit and who holds it, a page that is its form (App\Http\Controllers\Admin\Store\ShowUnit, SVC-1,
    SVC-12, W-24, ADM-1, D317): $read is the unit with its holding and whether that holding is paid through
    today, as readItemUnit answers it.

    Under its head (<x-record-head>, the part #unitHead), which stays in view: the way back and stepping
    ($steps), "Unit" and its number with whether it is free, held or retired beside it, Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    units, and More, which holds its acts: "It is empty", for a unit whose holding has ended or expired, which
    sends $emptyKey once, and Delete, for a unit nobody holds, each an "are you sure" box that carries the
    unit's version tag as it was read (App\Support\Admin\RecordTags), each drawn disabled, with the kit's
    sentence, for a person who may not make the call it makes. A retired unit ($retired) has no Save and no
    More, and its fields are disabled. Each act and Save redraw the head and the form (ShowUnit::UNIT), the page
    asking first where the form holds changes not saved; Delete goes to the item's page, since the unit is gone.
    A refusal of either box is said as the page's notice.

    The part #unitDetails holds the form (#unitForm, PATCH to admin.store.unit.change, acting in place), with
    $etag, the unit's version tag as the page read it or as it was sent where it comes back refused, its
    refusal, and in hidden fields the number and the location as drawn, so a form sent unchanged sends nothing.
    Its one section, Unit: Number and Location, each drawn disabled with the kit's sentence where $fieldsOpen
    is false; then, as text, its status and, for a held one, the holder, the item, whether it is paid and
    where the holding stands, with a link to the holding. Every address of the page that comes back to it
    keeps where it was opened from ($kept).
--}}
@use('App\Http\Controllers\Admin\Store\ConfirmUnitEmpty')
@use('App\Http\Controllers\Admin\Store\RetireUnit')
@use('App\Http\Controllers\Admin\Store\SaveUnit')
@use('App\Http\Controllers\Admin\Store\ShowUnit')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@php
    $unit = $read->unit;
    $holding = $read->holding;
    $title = 'Unit '.$unit->number;
    $form = SaveUnit::FORM;
    $whyOff = $fieldsOpen || $retired ? null : NoPermission::WORDS;
    $state = ItemWords::unitState($unit);
    $tone = match ($state) { 'Free' => 'success', 'Held' => 'info', default => 'neutral' };
    $emptied = $holding !== null && ItemWords::waitsToBeEmptied($holding);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="unitHead" :tone="$tone" :form="$retired ? null : ShowUnit::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.store.unit', ['itemUnitId' => $unit->id, ...$kept])" :redraw="ShowUnit::UNIT" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="unitHeadStatus">{{ $state }}</x-status>
        </x-slot:line>
        @if (! $retired && ($emptied || ! $unit->held))
            <x-slot:actions>
                @if ($emptied)
                    <x-permitted-action item operation="confirmUnitEmpty" label="It is empty" testid="confirmEmpty">
                        <x-confirm-action item id="confirmEmpty" testid="confirmEmpty" label="It is empty" title="Is unit {{ $unit->number }} empty?" tone="primary" confirm="It is empty"
                                          :action="route('admin.store.unit.empty', ['itemUnitId' => $unit->id, ...$kept])" :target="\App\Http\Controllers\Admin\Store\ShowUnit::UNIT"
                                          :etag="RecordTags::forForm(request(), ConfirmUnitEmpty::FORM, $read->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emptyKey }}"></x-slot:fields>
                            <p class="mb-0">It is free from now on.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if (! $unit->held)
                    <x-permitted-action item operation="retireItemUnit" label="Delete" testid="retireUnit">
                        <x-confirm-action item id="retireUnit" testid="retireUnit" label="Delete" title="Delete unit {{ $unit->number }}?" confirm="Delete" method="delete"
                                          :action="route('admin.store.unit.retire', ['itemUnitId' => $unit->id, ...$kept])" :target="\App\Http\Controllers\Admin\Store\ShowUnit::UNIT"
                                          :etag="RecordTags::forForm(request(), RetireUnit::FORM, $read->etag)">
                            <p class="mb-0">It can no longer be assigned. Its number can be given to another unit.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => RetireUnit::FORM, 'asNotice' => true])
        @include('admin.shared.formRefusal', ['form' => ConfirmUnitEmpty::FORM, 'asNotice' => true])
        <div id="unitDetails" data-mh-part>
            <form id="{{ ShowUnit::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.store.unit.change', ['itemUnitId' => $unit->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Store\ShowUnit::UNIT }}" data-testid="unitForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="unitRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <x-record-section id="unitSection" title="Unit" card testid="sectionUnit">
                    <input type="hidden" name="{{ SaveUnit::DRAWN_NUMBER }}" value="{{ $unit->number }}">
                    <input type="hidden" name="{{ SaveUnit::DRAWN_LOCATION }}" value="{{ $unit->location }}">
                    <fieldset class="mb-3" @disabled(! $fieldsOpen) data-testid="unitFields">
                        @if ($whyOff !== null)
                            <div class="form-hint mb-2" data-testid="unitFieldsNoPermission">{{ $whyOff }}</div>
                        @endif
                        <x-field :form="$form" :faults="$faults" field="number" label="Number" :value="$unit->number" :required="$fieldsOpen" hint="As it is labeled, such as 14 or B-3. Letters and digits, with spaces, dots and dashes inside it." autocomplete="off" />
                        <x-field :form="$form" :faults="$faults" field="location" label="Location" :value="$unit->location" :required="$fieldsOpen" hint="As a person finds it, such as Rack B, top shelf." autocomplete="off" />
                    </fieldset>
                    <dl class="row mb-0" data-testid="unit">
                        <dt class="col-5 col-md-3">Status</dt>
                        <dd class="col-7 col-md-9" data-testid="unitState">{{ $state }}</dd>
                        @if ($holding !== null)
                            <dt class="col-5 col-md-3">Assigned to</dt>
                            <dd class="col-7 col-md-9" data-testid="unitHolder"><x-person-link :id="$holding->holder->id" :name="$holding->holder->name" /></dd>
                            <dt class="col-5 col-md-3">Item</dt>
                            <dd class="col-7 col-md-9"><a href="{{ route('admin.store.recurring', ['recurringItemId' => $holding->id]) }}" data-testid="unitRecurring">{{ $holding->item->name }}</a>, {{ ItemWords::state($holding->state) }}</dd>
                            <dt class="col-5 col-md-3">Paid</dt>
                            <dd class="col-7 col-md-9" data-testid="unitPaid">{{ $read->paid ? 'Yes, through '.MembershipWords::day($holding->paidThrough) : 'No' }}</dd>
                        @elseif ($unit->held)
                            <dt class="col-5 col-md-3">Assigned to</dt>
                            <dd class="col-7 col-md-9">You cannot see who has it.</dd>
                        @endif
                    </dl>
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
