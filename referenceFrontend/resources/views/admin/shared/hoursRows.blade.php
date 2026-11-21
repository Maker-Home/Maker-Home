{{--
    The rows of the form that sets weekly hours (ACC-16, MEM-3), the one set of fields of a plan's Edit
    hours (admin.memberships.hoursForm) and an area's (admin.places.hoursForm), each opened in a modal from
    its Hours card. $form is the form's name on its page, as its refusal names it; $periods the hours as the
    API answered them. One row for each period: Day, a choice of Monday to Sunday; Opens and Closes, each a
    text field taking HH:MM as typed; Remove. Then one empty row under "Add hours"; more are had by saving
    and opening the form again, as an item's "Included with" rows are (admin.store.includedUnits). After a
    refused sending every row is drawn as it was sent (App\Support\Admin\HoursInput::rows()), a refusal
    that names a row's field is drawn beside that row, and one that names none of them above the rows,
    each in the server's words. The frontend checks no time: the server does.
--}}
@use('App\Support\Admin\HoursInput')
@use('App\Support\Admin\HoursWords')
@php
    $field = HoursInput::FIELD;
    $hoursRows = HoursInput::rows($periods, $faults->form === $form && is_array(old($field)) ? old($field) : null);
    $addAt = array_key_last($hoursRows);
    $rowFaults = [];
    $listFaults = [];
    foreach ($faults->refusalFor($form)?->fields ?? [] as $named => $words) {
        $named = (string) $named;
        if (preg_match('/^'.$field.'\.(\d+)\.(\w+)$/', $named, $at) === 1 && isset($hoursRows[(int) $at[1]])) {
            $rowFaults[(int) $at[1]][$at[2]] = $words;
        } elseif ($named === $field || str_starts_with($named, $field.'.')) {
            $listFaults[$words] = $words;
        }
    }
@endphp
<p class="form-hint mt-0" data-testid="hoursHint">Use 24-hour time, such as 09:00 and 17:30, in the organization's time zone. Use 24:00 for midnight. Leave no rows to allow every hour.</p>
@foreach ($listFaults as $words)
    <div class="invalid-feedback d-block mb-2" data-testid="hoursFault">{{ $words }}</div>
@endforeach
@foreach ($hoursRows as $place => $row)
    @php
        $rowId = $form.'-hours-'.$place;
        $name = $field.'['.$place.']';
        $adding = $place === $addAt;
        $faultsHere = $rowFaults[$place] ?? [];
    @endphp
    @if ($adding)
        <div class="form-label mt-3" data-testid="addHours">Add hours</div>
    @endif
    <div class="row g-2 align-items-end mb-2" data-testid="{{ $adding ? 'hoursNewRow' : 'hoursRow' }}">
        <div class="col-sm-4">
            <label class="form-label" for="{{ $rowId }}-day">Day</label>
            <select @class(['form-select', 'is-invalid' => isset($faultsHere[HoursInput::DAY])]) id="{{ $rowId }}-day" name="{{ $name }}[{{ HoursInput::DAY }}]">
                @foreach (HoursWords::DAYS as $value => $words)
                    <option value="{{ $value }}" @selected($row['dayOfWeek'] === $value)>{{ $words }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-sm-3">
            <label class="form-label" for="{{ $rowId }}-opens">Opens</label>
            <input @class(['form-control', 'is-invalid' => isset($faultsHere[HoursInput::OPENS])]) type="text" placeholder="09:00" id="{{ $rowId }}-opens" name="{{ $name }}[{{ HoursInput::OPENS }}]" value="{{ $row['opens'] }}" autocomplete="off">
        </div>
        <div class="col-6 col-sm-3">
            <label class="form-label" for="{{ $rowId }}-closes">Closes</label>
            <input @class(['form-control', 'is-invalid' => isset($faultsHere[HoursInput::CLOSES])]) type="text" placeholder="17:00" id="{{ $rowId }}-closes" name="{{ $name }}[{{ HoursInput::CLOSES }}]" value="{{ $row['closes'] }}" autocomplete="off">
        </div>
        <div class="col-sm-2 mb-2">
            @unless ($adding)
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="{{ $name }}[{{ HoursInput::REMOVE }}]" value="1" @checked($row['remove']) data-testid="hoursRemove">
                    <span class="form-check-label">Remove</span>
                </label>
            @endunless
        </div>
        @foreach ($faultsHere as $words)
            <div class="col-12 mt-0">
                <div class="invalid-feedback d-block" data-testid="hoursRowFault">{{ $words }}</div>
            </div>
        @endforeach
    </div>
@endforeach
