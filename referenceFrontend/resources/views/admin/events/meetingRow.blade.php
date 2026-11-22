{{--
    One row of the times form's meetings (admin.events.meetings, drawn by <x-repeater>): Starts and Ends,
    each a date and a time in the organization's zone. A row of a meeting the event has keeps the
    meeting's id, so the meeting keeps its row when it moves, and the moments it was drawn with, so a time
    sent back as drawn keeps its moment where the clocks repeat an hour. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; $row its values (`id`, `startsAt`,
    `endsAt`, `shownStartsAt`, `shownEndsAt`); a fault the refusal names on a time is drawn under it.
--}}
<div data-testid="meetingRow">
    @if ($row['id'] !== '')
        <input type="hidden" name="meetings[{{ $place }}][id]" value="{{ $row['id'] }}">
        <input type="hidden" name="meetings[{{ $place }}][shownStartsAt]" value="{{ $row['shownStartsAt'] }}">
        <input type="hidden" name="meetings[{{ $place }}][shownEndsAt]" value="{{ $row['shownEndsAt'] }}">
    @endif
    <div class="row g-2">
        @foreach (['startsAt' => 'Starts', 'endsAt' => 'Ends'] as $cellName => $label)
            @php
                $field = 'meetings.'.$place.'.'.$cellName;
                $inputId = $form.'-meetings-'.$place.'-'.$cellName;
                $fault = $faults->fieldFor($form, $field);
            @endphp
            <div class="col-12 col-sm-6">
                <label class="form-label" for="{{ $inputId }}">{{ $label }}</label>
                <input type="datetime-local" @class(['form-control', 'is-invalid' => $fault !== null]) id="{{ $inputId }}"
                       name="meetings[{{ $place }}][{{ $cellName }}]" value="{{ $row[$cellName] }}"
                       @if ($fault !== null) aria-invalid="true" aria-describedby="{{ $inputId }}-error" @endif>
                @if ($fault !== null)
                    <div class="invalid-feedback" id="{{ $inputId }}-error">{{ $fault }}</div>
                @endif
            </div>
        @endforeach
    </div>
</div>
