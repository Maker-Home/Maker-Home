{{--
    One row of an event's meetings (admin.events.dateAndTime, drawn by <x-repeater>): Starts and Ends,
    each a date and a time in the organization's zone. A row of a meeting the event has keeps the
    meeting's id, so the meeting keeps its row when it moves, and the moments it was drawn with, so a time
    sent back as drawn keeps its moment where the clocks repeat an hour. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values (`id`, `startsAt`,
    `endsAt`, `shownStartsAt`, `shownEndsAt`, and `areas`, the rows of its areas by their place); a fault
    the refusal names on a time is drawn under it. Under the times stand its Areas
    (admin.events.meetingAreas), offered from $areaChoices, shown while Location is An area (EVT-25), as
    $placeTypeNow, the Location the form is drawn with, says.
--}}
<div data-testid="meetingRow">
    @if ($row['id'] !== '')
        <input type="hidden" name="meetings[{{ $place }}][id]" value="{{ $row['id'] }}">
        <input type="hidden" name="meetings[{{ $place }}][shownStartsAt]" value="{{ $row['shownStartsAt'] }}">
        <input type="hidden" name="meetings[{{ $place }}][shownEndsAt]" value="{{ $row['shownEndsAt'] }}">
    @endif
    <x-field-row>
        @foreach (['startsAt' => 'Starts', 'endsAt' => 'Ends'] as $cellName => $label)
            @php
                $field = 'meetings.'.$place.'.'.$cellName;
                $inputId = $form.'-meetings-'.$place.'-'.$cellName;
            @endphp
            <x-field :field="$field" :error="$faults->fieldFor($form, $field)" :name="'meetings['.$place.']['.$cellName.']'" :id="$inputId" :label="$label" type="datetime-local" width="medium" :value="$row[$cellName]" />
        @endforeach
    </x-field-row>
    @include('admin.events.meetingAreas', ['form' => $form, 'faults' => $faults, 'prefix' => 'meetings.'.$place.'.areas', 'rows' => is_array($row['areas'] ?? null) ? $row['areas'] : [], 'areaChoices' => $areaChoices, 'mark' => \App\Support\Kit\Repeater::INNER_PLACE, 'shownWithPlace' => true, 'placeTypeNow' => $placeTypeNow ?? null])
</div>
