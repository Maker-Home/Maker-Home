{{--
    Ask to move (App\Http\Controllers\Portal\Teaching\ShowAskToMove, EVT-11, POR-12), a page of its own
    made for a phone (<x-modal-page>): for each meeting ($rows, the first first) its date, start time and
    end time, filled with what stands and kept as typed after a refusal, each row keeping its meeting's id.
    Where the course's length is known ($row['endShown'] not null) the end is shown, worked out from the
    start, and is not a field;
    Area, a choice among $areas with the present one ($areaNow) chosen, drawn only where $areas holds any;
    Reason; and Send request. A double booking or any other refusal is drawn at the top in the server's
    words and at each field it names. $idempotencyKey is the key the form sends, so a second press asks once.
--}}
@use('App\ApiClient\EventChangeRequestType')
@use('App\Http\Controllers\Portal\Teaching\ShowAskToMove')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor($form);
    $refused = $faults->form === $form;
    $areaChosen = $refused && is_string(old('areaId')) ? old('areaId') : $areaNow;
    $areaFault = $faults->fieldFor($form, 'areaId');
    $meetingsFault = $faults->fieldFor($form, 'meetings');
@endphp
<x-layouts.portal :title="ShowAskToMove::TITLE" width="reading">
    <x-modal-page :title="ShowAskToMove::TITLE" id="askToMove" testid="askToMoveForm" save="Send request"
                  :back="$back" :action="$action" :refusal="$refusal">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="type" value="{{ EventChangeRequestType::Move->value }}">
        @foreach ($rows as $index => $row)
            <fieldset class="mb-3" data-testid="moveMeeting">
                @if (count($rows) > 1)
                    <legend class="form-label">Meeting {{ $index + 1 }}</legend>
                @endif
                <input type="hidden" name="meetings[{{ $index }}][id]" value="{{ $row['id'] }}">
                @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.'.$index.'.date', 'apiField' => 'meetings.'.$index.'.date', 'name' => 'meetings['.$index.'][date]', 'label' => 'Date', 'type' => 'date', 'required' => true, 'value' => $row['date']])
                @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.'.$index.'.startTime', 'apiField' => 'meetings.'.$index.'.startsAt', 'name' => 'meetings['.$index.'][startTime]', 'label' => 'Start time', 'type' => 'time', 'required' => true, 'value' => $row['startTime']])
                @if ($row['endShown'] === null)
                    @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.'.$index.'.endTime', 'apiField' => 'meetings.'.$index.'.endsAt', 'name' => 'meetings['.$index.'][endTime]', 'label' => 'End time', 'type' => 'time', 'required' => true, 'value' => $row['endTime']])
                @else
                    <div class="mb-3" data-testid="endShown">
                        <span class="form-label">End time</span>
                        <p class="form-control-plaintext mb-0">{{ $row['endShown'] }}</p>
                    </div>
                @endif
            </fieldset>
        @endforeach
        @if ($meetingsFault !== null)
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
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.portal>
