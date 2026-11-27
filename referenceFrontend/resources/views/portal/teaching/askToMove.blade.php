{{--
    Ask to move (App\Http\Controllers\Portal\Teaching\ShowAskToMove, EVT-11, POR-12), a page of its own
    made for a phone (<x-modal-page>): for each meeting ($rows, the first first) its date, start time and
    end time, filled with what stands and kept as typed after a refusal, each row keeping its meeting's id.
    Where the course's length is known ($row['endShown'] not null) the end is shown, worked out from the
    start, and is not a field;
    Area, a choice among $areas with the present one ($areaNow) chosen, drawn only where $areas holds any;
    Reason; and Send request. Where the move would be made at once ($atOnce) the page is Move this class
    ($title) and its button Move ($save), and the form carries RequestChange::AT_ONCE. A double booking
    is the warning Schedule a class draws (admin.events.doubleBooking), with Move anyway beside the
    form's button, which sends the same with the double booking allowed; it is a submit button with a
    name and a value, so it works with script off. Any other refusal is drawn at the top in the server's
    words and at each field it names. $idempotencyKey is the key the form sends, so a second press asks once.
--}}
@use('App\ApiClient\EventChangeRequestType')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Portal\Teaching\RequestChange')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $refused = $faults->form === $form;
    $areaChosen = $refused && is_string(old('areaId')) ? old('areaId') : $areaNow;
    $areaFault = $faults->fieldFor($form, 'areaId');
    $meetingsFault = $faults->fieldFor($form, 'meetings');
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="askToMove" testid="askToMoveForm" :save="$save"
                  :back="$back" :action="$action" :refusal="$doubleBooked ? null : $refusal">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <x-slot:actions>
            @if ($doubleBooked)
                <button type="submit" class="btn btn-warning" name="{{ RequestChange::DOUBLE_BOOKING }}" value="1" data-testid="moveAnyway">Move anyway</button>
            @endif
        </x-slot:actions>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="type" value="{{ EventChangeRequestType::Move->value }}">
        @if ($atOnce)
            <input type="hidden" name="{{ RequestChange::AT_ONCE }}" value="1">
        @endif
        @foreach ($rows as $index => $row)
            <fieldset class="mb-3" data-testid="moveMeeting">
                @if (count($rows) > 1)
                    <legend class="form-label">Meeting {{ $index + 1 }}</legend>
                @endif
                <input type="hidden" name="meetings[{{ $index }}][id]" value="{{ $row['id'] }}">
                <x-field :form="$form" :faults="$faults" :field="'meetings.'.$index.'.date'" :name="'meetings['.$index.'][date]'" label="Date" type="date" :value="$row['date']" required :api-field="'meetings.'.$index.'.date'" />
                <x-field :form="$form" :faults="$faults" :field="'meetings.'.$index.'.startTime'" :name="'meetings['.$index.'][startTime]'" label="Start time" type="time" :value="$row['startTime']" required :api-field="'meetings.'.$index.'.startsAt'" />
                @if ($row['endShown'] === null)
                    <x-field :form="$form" :faults="$faults" :field="'meetings.'.$index.'.endTime'" :name="'meetings['.$index.'][endTime]'" label="End time" type="time" :value="$row['endTime']" required :api-field="'meetings.'.$index.'.endsAt'" />
                @else
                    <div class="mb-3" data-testid="endShown">
                        <span class="form-label">End time</span>
                        <p class="form-control-plaintext mb-0">{{ $row['endShown'] }}</p>
                    </div>
                @endif
            </fieldset>
        @endforeach
        @if ($meetingsFault !== null && ! $doubleBooked)
            <div class="invalid-feedback d-block mb-3" data-testid="meetingsFault">{{ $meetingsFault }}</div>
        @endif
        @if ($areas !== [])
            <div class="mb-3">
                <label class="form-label" for="{{ $form }}-areaId">Area</label>
                <select @class(['form-select', 'is-invalid' => $areaFault !== null]) id="{{ $form }}-areaId" name="areaId"
                        @if ($areaFault !== null) aria-invalid="true" aria-describedby="{{ $form }}-areaId-error" @endif>
                    @if ($areaNow === '')
                        <option value="">Choose an area</option>
                    @endif
                    @foreach ($areas as $area)
                        <option value="{{ $area['id'] }}" @selected($areaChosen === $area['id'])>{{ $area['name'] }}</option>
                    @endforeach
                </select>
                @if ($areaFault !== null)
                    <div class="invalid-feedback" id="{{ $form }}-areaId-error">{{ $areaFault }}</div>
                @endif
            </div>
        @endif
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" required />
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
    </x-modal-page>
</x-layouts.portal>
