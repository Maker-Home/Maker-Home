{{--
    One row of the weekly hours, drawn by the repeater as a table: Day, a choice of Monday to Sunday, Opens and
    Closes, each a text field taking HH:MM as typed, and Remove, each in a cell of its own. $place is the row's
    place, or the repeater's placeholder in the template of an empty row; $row its values (`dayOfWeek`, `opens`,
    `closes`); $remove the Remove control; $rowFaults what a refusal said of each row's fields, by place, drawn
    in a second row under it, one cell across the table ($span columns).
--}}
@use('App\Support\Admin\HoursInput')
@use('App\Support\Admin\HoursWords')
@php
    $rowId = $form.'-hours-'.$place;
    $name = HoursInput::FIELD.'['.$place.']';
    $faultsHere = $rowFaults[$place] ?? [];
@endphp
<tr data-testid="hoursRow">
    <td>
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::DAY" :name="$name.'['.HoursInput::DAY.']'" :id="$rowId.'-day'" label="Day" type="select" width="medium" :options="HoursWords::DAYS" :value="$row['dayOfWeek']"
                 :class="isset($faultsHere[HoursInput::DAY]) ? 'is-invalid' : ''" />
    </td>
    <td>
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::OPENS" :name="$name.'['.HoursInput::OPENS.']'" :id="$rowId.'-opens'" label="Opens" width="short" placeholder="09:00" :value="$row['opens']" autocomplete="off"
                 :class="isset($faultsHere[HoursInput::OPENS]) ? 'is-invalid' : ''" />
    </td>
    <td>
        <x-field :field="HoursInput::FIELD.'.'.$place.'.'.HoursInput::CLOSES" :name="$name.'['.HoursInput::CLOSES.']'" :id="$rowId.'-closes'" label="Closes" width="short" placeholder="17:00" :value="$row['closes']" autocomplete="off"
                 :class="isset($faultsHere[HoursInput::CLOSES]) ? 'is-invalid' : ''" />
    </td>
    {{ $remove }}
</tr>
@if ($faultsHere !== [])
    <tr>
        <td colspan="{{ $span }}">
            @foreach ($faultsHere as $words)
                <div class="invalid-feedback d-block mb-3" data-testid="hoursRowFault">{{ $words }}</div>
            @endforeach
        </td>
    </tr>
@endif
