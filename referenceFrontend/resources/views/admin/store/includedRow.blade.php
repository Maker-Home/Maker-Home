{{--
    One row of the item form's "Included with" (admin.store.includedUnits, drawn by <x-repeater> as a
    table): Type (Plan, Role, Certification), then a choice of that type's records as $included holds them,
    with the row's own record added by its name ($row['name']) where the list lacks it, then Units, a whole
    number from 1, each in a cell of its own, and Remove ($remove) last. Only the choice of records the row's
    Type takes is shown (<x-fits>), and the frontend sends only the one its Type names. A type whose records
    the person may not list is drawn disabled in Type, with its sentence under it ($deniedWords). A row
    already there of a type the person may not list is drawn read only with its record's name and its
    units, and is sent as it is, so a save keeps it; an empty row where they may list no type at all is
    drawn disabled and sends nothing; a row kept as it is stands in one cell across the table ($span
    columns, less Remove's). $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template
    of an empty row; $row its values (`type`, `id`, `units`, `name`); $listable the types the person may list.
--}}
@use('App\ApiClient\IncludedUnitType')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Support\Admin\IncludedWords')
@php
    $rowId = $form.'-included-'.$place;
    $name = ItemInput::INCLUDED.'['.$place.']';
    $rowType = IncludedUnitType::tryFrom($row['type']) ?? IncludedUnitType::Plan;
    if ($row['id'] === '' && $listable !== [] && ! in_array($rowType, $listable, true)) {
        $rowType = $listable[0];
    }
    $choices = $included[$rowType->value]['choices'];
    $kept = $choices === null && $row['id'] !== '';
@endphp
<tr data-testid="includedRow">
    @if ($kept)
        <td colspan="{{ $span - 1 }}">
            <input type="hidden" name="{{ $name }}[{{ ItemInput::TYPE }}]" value="{{ $rowType->value }}">
            <input type="hidden" name="{{ $name }}[{{ ItemInput::idField($rowType->value) }}]" value="{{ $row['id'] }}">
            <input type="hidden" name="{{ $name }}[{{ ItemInput::UNITS }}]" value="{{ $row['units'] }}">
            <div class="mb-3" data-testid="includedKept">{{ $row['name'] ?? '—' }}{{ $rowType === IncludedUnitType::Plan ? '' : ' ('.strtolower(IncludedWords::typeLabel($rowType)).')' }}, {{ IncludedWords::units((int) $row['units']) }}</div>
        </td>
    @else
        <td>
            <x-field :field="ItemInput::INCLUDED.'.'.$place.'.'.ItemInput::TYPE" :name="$name.'['.ItemInput::TYPE.']'" :id="$rowId.'-type'" label="Type" type="select" testid="includedType" :disabled="$choices === null"
                     :hint="$deniedWords !== [] ? implode(' ', $deniedWords) : null">
                @foreach (IncludedUnitType::cases() as $type)
                    <option value="{{ $type->value }}" @selected($type === $rowType) @disabled($included[$type->value]['choices'] === null)>{{ IncludedWords::typeLabel($type) }}</option>
                @endforeach
            </x-field>
        </td>
        <td>
            @foreach ($listable as $type)
                @php
                    $field = ItemInput::idField($type->value);
                    $own = $type === $rowType ? $row['id'] : '';
                    $records = $included[$type->value]['choices'] ?? [];
                    $label = IncludedWords::typeLabel($type);
                @endphp
                <x-fits :when="$name.'['.ItemInput::TYPE.']:'.$type->value" :current="$rowType->value" data-testid="includedChoice">
                    <x-field :field="ItemInput::INCLUDED.'.'.$place.'.'.$field" :name="$name.'['.$field.']'" :id="$rowId.'-'.$field" :label="$label" type="select">
                        @if ($own === '')
                            <option value="" selected>Choose a {{ strtolower($label) }}</option>
                        @elseif (! isset($records[$own]))
                            <option value="{{ $own }}" selected>{{ $row['name'] ?? '—' }}</option>
                        @endif
                        @foreach ($records as $recordId => $recordName)
                            <option value="{{ $recordId }}" @selected($own === (string) $recordId)>{{ $recordName }}</option>
                        @endforeach
                    </x-field>
                </x-fits>
            @endforeach
        </td>
        <td><x-field :field="ItemInput::INCLUDED.'.'.$place.'.'.ItemInput::UNITS" :name="$name.'['.ItemInput::UNITS.']'" :id="$rowId.'-units'" label="Units" type="number" width="short" min="1" step="1" :value="$row['units']" autocomplete="off" :disabled="$choices === null" /></td>
    @endif
    {{ $remove }}
</tr>
