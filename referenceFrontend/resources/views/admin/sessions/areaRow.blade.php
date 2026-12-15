{{--
    One area a session books (admin.events.areas, drawn by <x-repeater> as a table): Area, chosen among $areaChoices,
    and From and Until, each in a cell of its own, and Remove ($remove) last, each a date and a time in the organization's zone, both empty for the whole session.
    A part drawn from the session keeps the moments it was drawn with, so one sent back as
    drawn keeps its moment where the clocks repeat an hour. $prefix is the dotted path of the rows; $place
    the row's place, or the mark in the template of an empty row; $row its values (`areaId`,
    `startsAt`, `endsAt`, `shownStartsAt`, `shownEndsAt`); a fault the refusal names on a field is drawn
    under it.
--}}
@php
    $base = $prefix.'.'.$place;
    $name = static fn (string $cell): string => preg_replace('/\.([^.]+)/', '[$1]', $base.'.'.$cell);
    $inputId = static fn (string $cell): string => $form.'-'.str_replace('.', '-', $base).'-'.$cell;
    $areaNow = $row['areaId'] ?? '';
@endphp
<tr data-testid="bookedArea">
    <td>
        @foreach (['shownStartsAt', 'shownEndsAt'] as $shownCell)
            @if (($row[$shownCell] ?? '') !== '')
                <input type="hidden" name="{{ $name($shownCell) }}" value="{{ $row[$shownCell] }}">
            @endif
        @endforeach
        <x-field :field="$base.'.areaId'" :error="$faults->fieldFor($form, $base.'.areaId')" :name="$name('areaId')" :id="$inputId('areaId')" label="Area" type="select">
            <option value="">Choose an area</option>
            @foreach ($areaChoices as $areaId => $areaName)
                <option value="{{ $areaId }}" @selected($areaNow === $areaId)>{{ $areaName }}</option>
            @endforeach
        </x-field>
    </td>
    @foreach (['startsAt' => 'From', 'endsAt' => 'Until'] as $cell => $label)
        <td>
            <x-field :field="$base.'.'.$cell" :error="$faults->fieldFor($form, $base.'.'.$cell)" :name="$name($cell)" :id="$inputId($cell)" :label="$label" type="datetime-local" width="medium" :value="$row[$cell] ?? ''" />
        </td>
    @endforeach
    {{ $remove }}
</tr>
