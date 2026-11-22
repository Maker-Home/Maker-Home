{{--
    One row of the weekly hours (admin.shared.hoursRows, drawn by <x-repeater>): Day, a choice of Monday
    to Sunday; Opens and Closes, each a text field taking HH:MM as typed. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values (`dayOfWeek`, `opens`,
    `closes`); $rowFaults what a refusal said of each row's fields, by place, drawn under the row.
--}}
@use('App\Support\Admin\HoursInput')
@use('App\Support\Admin\HoursWords')
@php
    $rowId = $form.'-hours-'.$place;
    $name = HoursInput::FIELD.'['.$place.']';
    $faultsHere = $rowFaults[$place] ?? [];
@endphp
<div class="row g-2 align-items-end" data-testid="hoursRow">
    <div class="col-sm-4">
        <label class="form-label" for="{{ $rowId }}-day">Day</label>
        <select @class(['form-select', 'is-invalid' => isset($faultsHere[HoursInput::DAY])]) id="{{ $rowId }}-day" name="{{ $name }}[{{ HoursInput::DAY }}]">
            @foreach (HoursWords::DAYS as $value => $words)
                <option value="{{ $value }}" @selected($row['dayOfWeek'] === $value)>{{ $words }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-6 col-sm-4">
        <label class="form-label" for="{{ $rowId }}-opens">Opens</label>
        <input @class(['form-control', 'is-invalid' => isset($faultsHere[HoursInput::OPENS])]) type="text" placeholder="09:00" id="{{ $rowId }}-opens" name="{{ $name }}[{{ HoursInput::OPENS }}]" value="{{ $row['opens'] }}" autocomplete="off">
    </div>
    <div class="col-6 col-sm-4">
        <label class="form-label" for="{{ $rowId }}-closes">Closes</label>
        <input @class(['form-control', 'is-invalid' => isset($faultsHere[HoursInput::CLOSES])]) type="text" placeholder="17:00" id="{{ $rowId }}-closes" name="{{ $name }}[{{ HoursInput::CLOSES }}]" value="{{ $row['closes'] }}" autocomplete="off">
    </div>
    @foreach ($faultsHere as $words)
        <div class="col-12 mt-0">
            <div class="invalid-feedback d-block" data-testid="hoursRowFault">{{ $words }}</div>
        </div>
    @endforeach
</div>
