{{--
    One unit and who holds it, a page that is its form (App\Http\Controllers\Admin\Store\ShowUnit, SVC-1,
    SVC-12, SVC-14, SVC-15, W-24, ADM-1, D317): $read is the unit, with where it stands today, and its holding,
    as readItemUnit answers it; $notices the first page of the messages sent to the holder about the holding, a
    Refusal, or null where no holding is given or the person may not list them.

    Under its head (<x-record-head>, the part #unitHead), which stays in view: the way back and stepping
    ($steps), "Unit" and its number with where it stands beside it, in its state's words and tone, Save, which
    sends the form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not
    change units, and More, which holds its acts: Confirm empty, for a unit to be cleared ($toClear), whose box
    takes an optional line of what was found and what became of it and sends $emptyKey once, and Delete, for a
    unit nobody holds, each an "are you sure" box that carries the
    unit's version tag as it was read (App\Support\Admin\RecordTags), each drawn disabled, with the kit's
    sentence, for a person who may not make the call it makes. A retired unit ($retired) has no Save and no
    More, and its fields are disabled. Each act and Save redraw the head and the form (ShowUnit::UNIT), the page
    asking first where the form holds changes not saved; Delete goes to the item's page, since the unit is gone.
    A refusal of either box is said as the page's notice.

    The part #unitDetails holds the form (#unitForm, PATCH to admin.store.unit.change, acting in place), with
    $etag, the unit's version tag as the page read it or as it was sent where it comes back refused, its
    refusal, and in hidden fields the number and the location as drawn, so a form sent unchanged sends nothing.
    Its one section, Unit: Number and Location, each drawn disabled with the kit's sentence where $fieldsOpen
    is false; then, as text, its status and, for a held one, the holder, the item and where the holding stands,
    with a link to the holding, the day it is paid through and the day it is to be cleared by where it is to
    be cleared. Under the form, for a held unit, the card Notices: each message sent to the holder about the
    holding, when, on which channel, which notice and its state. Every address of the page that comes back to
    it keeps where it was opened from ($kept).
--}}
@use('App\Http\Controllers\Admin\Store\ConfirmUnitEmpty')
@use('App\Http\Controllers\Admin\Store\RetireUnit')
@use('App\Http\Controllers\Admin\Store\SaveUnit')
@use('App\Http\Controllers\Admin\Store\ShowUnit')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\RecoveryWords')
@use('App\ApiClient\Refusal')
@use('App\ApiClient\UnitState')
@use('App\Support\Kit\NoPermission')
@php
    $unit = $read->unit;
    $holding = $read->holding;
    $title = 'Unit '.$unit->number;
    $form = SaveUnit::FORM;
    $whyOff = $fieldsOpen || $retired ? null : NoPermission::WORDS;
    $state = ItemWords::unitState($unit);
    $tone = ItemWords::unitStateTone($unit)->value;
    $held = in_array($unit->state, [UnitState::Paid, UnitState::Overdue, UnitState::ToClear], true);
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
        @if (! $retired && ($toClear || ! $held))
            <x-slot:actions>
                @if ($toClear)
                    <x-permitted-action item operation="confirmUnitEmpty" label="Confirm empty" testid="confirmEmpty">
                        <x-confirm-action item id="confirmEmpty" testid="confirmEmpty" label="Confirm empty" title="Is unit {{ $unit->number }} empty?" tone="primary" confirm="Confirm empty"
                                          :action="route('admin.store.unit.empty', ['itemUnitId' => $unit->id, ...$kept])" :target="\App\Http\Controllers\Admin\Store\ShowUnit::UNIT"
                                          :etag="RecordTags::forForm(request(), ConfirmUnitEmpty::FORM, $read->etag)">
                            <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emptyKey }}"></x-slot:fields>
                            <p>It is free from now on.</p>
                            <x-field :form="ConfirmUnitEmpty::FORM" :faults="$faults" field="note" label="What was found, and what became of it" :type="\App\Enums\FieldType::Textarea" hint="Optional." :maxlength="ConfirmUnitEmpty::NOTE_LENGTH" />
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if (! $held)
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
                        <x-field :form="$form" :faults="$faults" field="number" label="Number" width="short" :value="$unit->number" :required="$fieldsOpen" hint="As it is labeled, such as 14 or B-3. Letters and digits, with spaces, dots and dashes inside it." autocomplete="off" />
                        <x-field :form="$form" :faults="$faults" field="location" label="Location" width="medium" :value="$unit->location" :required="$fieldsOpen" hint="As a person finds it, such as Rack B, top shelf." autocomplete="off" />
                    </fieldset>
                    <dl class="row mb-0" data-testid="unit">
                        <dt class="col-5 col-md-3">Status</dt>
                        <dd class="col-7 col-md-9" data-testid="unitState">{{ $state }}</dd>
                        @if ($holding !== null)
                            <dt class="col-5 col-md-3">Assigned to</dt>
                            <dd class="col-7 col-md-9" data-testid="unitHolder"><x-person-link :id="$holding->holder->id" :name="$holding->holder->name" /></dd>
                            <dt class="col-5 col-md-3">Item</dt>
                            <dd class="col-7 col-md-9"><a href="{{ route('admin.store.recurring', ['recurringItemId' => $holding->id]) }}" data-testid="unitRecurring">{{ $holding->item->name }}</a>, {{ ItemWords::state($holding->state) }}</dd>
                            <dt class="col-5 col-md-3">Paid through</dt>
                            <dd class="col-7 col-md-9" data-testid="unitPaid">{{ $holding->paidThrough !== null ? MembershipWords::day($holding->paidThrough) : 'Not yet paid' }}</dd>
                            @if ($unit->clearBy !== null)
                                <dt class="col-5 col-md-3">To be cleared by</dt>
                                <dd class="col-7 col-md-9" data-testid="unitClearBy">{{ MembershipWords::day($unit->clearBy) }}</dd>
                            @endif
                        @elseif ($held)
                            <dt class="col-5 col-md-3">Assigned to</dt>
                            <dd class="col-7 col-md-9">You cannot see who has it.</dd>
                        @endif
                    </dl>
                </x-record-section>
            </form>
        </div>
        @if ($notices !== null)
            <x-record-section id="unitNoticesSection" title="Notices" testid="sectionNotices">
                <x-card title="Notices" id="unitNoticesTitle" flush testid="unitNotices" :level="3">
                    @if ($notices instanceof Refusal)
                        <div class="card-body"><x-refusal :refusal="$notices" /></div>
                    @elseif ($notices->items === [])
                        <x-empty testid="noNotices">No notice was sent about this unit's holding.</x-empty>
                    @else
                        <x-table label="Notices" :headings="['When', 'Channel', 'Notice', 'Status']">
                            @foreach ($notices->items as $message)
                                <tr data-testid="unitNotice">
                                    <td>@if ($message->sentAt !== null)<x-moment :at="$message->sentAt" />@else Not yet @endif</td>
                                    <td>{{ RecoveryWords::channel($message->channel) }}</td>
                                    <td>{{ ItemWords::notice($message->notificationKey) }}</td>
                                    <td>{{ RecoveryWords::messageState($message->state) }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                </x-card>
            </x-record-section>
        @endif
    </div>
</x-layouts.admin>
