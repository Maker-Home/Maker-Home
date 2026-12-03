{{--
    One area of a meeting (admin.events.meetingAreas, drawn by <x-repeater>): Area, chosen among
    $areaChoices, and From and Until, each a date and a time in the organization's zone, both empty for the
    whole meeting. A part drawn from the meeting keeps the moments it was drawn with, so one sent back as
    drawn keeps its moment where the clocks repeat an hour. $prefix is the dotted path of the rows; $place
    the row's place, or the list's mark in the template of an empty row; $row its values (`areaId`,
    `startsAt`, `endsAt`, `shownStartsAt`, `shownEndsAt`); a fault the refusal names on a field is drawn
    under it.
--}}
@php
    $base = $prefix.'.'.$place;
    $name = static fn (string $cell): string => preg_replace('/\.([^.]+)/', '[$1]', $base.'.'.$cell);
    $inputId = static fn (string $cell): string => $form.'-'.str_replace('.', '-', $base).'-'.$cell;
    $areaNow = $row['areaId'] ?? '';
@endphp
<div data-testid="meetingArea">
    @foreach (['shownStartsAt', 'shownEndsAt'] as $shownCell)
        @if (($row[$shownCell] ?? '') !== '')
            <input type="hidden" name="{{ $name($shownCell) }}" value="{{ $row[$shownCell] }}">
        @endif
    @endforeach
    <div class="row g-2">
        <div class="col-12 col-sm-4">
            <x-field :field="$base.'.areaId'" :error="$faults->fieldFor($form, $base.'.areaId')" :name="$name('areaId')" :id="$inputId('areaId')" label="Area" type="select">
                <option value="">Choose an area</option>
                @foreach ($areaChoices as $areaId => $areaName)
                    <option value="{{ $areaId }}" @selected($areaNow === $areaId)>{{ $areaName }}</option>
                @endforeach
            </x-field>
        </div>
        @foreach (['startsAt' => 'From', 'endsAt' => 'Until'] as $cell => $label)
            <div class="col-12 col-sm-4">
                <x-field :field="$base.'.'.$cell" :error="$faults->fieldFor($form, $base.'.'.$cell)" :name="$name($cell)" :id="$inputId($cell)" :label="$label" type="datetime-local" :value="$row[$cell] ?? ''" />
            </div>
        @endforeach
    </div>
</div>
