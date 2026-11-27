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
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::DAY" :name="$name.'['.HoursInput::DAY.']'" :id="$rowId.'-day'" label="Day" type="select" :options="HoursWords::DAYS" :value="$row['dayOfWeek']"
                 :class="isset($faultsHere[HoursInput::DAY]) ? 'is-invalid' : ''" />
    </div>
    <div class="col-6 col-sm-4">
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::OPENS" :name="$name.'['.HoursInput::OPENS.']'" :id="$rowId.'-opens'" label="Opens" placeholder="09:00" :value="$row['opens']" autocomplete="off"
                 :class="isset($faultsHere[HoursInput::OPENS]) ? 'is-invalid' : ''" />
    </div>
    <div class="col-6 col-sm-4">
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::CLOSES" :name="$name.'['.HoursInput::CLOSES.']'" :id="$rowId.'-closes'" label="Closes" placeholder="17:00" :value="$row['closes']" autocomplete="off"
                 :class="isset($faultsHere[HoursInput::CLOSES]) ? 'is-invalid' : ''" />
    </div>
    @foreach ($faultsHere as $words)
        <div class="col-12 mt-0">
            <div class="invalid-feedback d-block" data-testid="hoursRowFault">{{ $words }}</div>
        </div>
    @endforeach
</div>
