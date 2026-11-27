{{--
    One row of the item form's "Included with" (admin.store.includedUnits, drawn by <x-repeater>): Type
    (Plan, Role, Certification), then a choice of that type's records as $included holds them, with the
    row's own record added by its name ($row['name']) where the list lacks it, then Units, a whole number
    from 1. formFits.js shows only the choice of records the row's Type takes (data-mh-shown-when); with
    script off every choice shows, and the frontend sends only the one its Type names. A type whose records
    the person may not list is drawn disabled in Type, with its sentence under it ($deniedWords). A row
    already there of a type the person may not list is drawn read only with its record's name and its
    units, and is sent as it is, so a save keeps it; an empty row where they may list no type at all is
    drawn disabled and sends nothing. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the
    template of an empty row; $row its values (`type`, `id`, `units`, `name`); $listable the types the
    person may list.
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
<div class="row g-2 align-items-end" data-testid="includedRow">
    @if ($kept)
        <input type="hidden" name="{{ $name }}[{{ ItemInput::TYPE }}]" value="{{ $rowType->value }}">
        <input type="hidden" name="{{ $name }}[{{ ItemInput::idField($rowType->value) }}]" value="{{ $row['id'] }}">
        <input type="hidden" name="{{ $name }}[{{ ItemInput::UNITS }}]" value="{{ $row['units'] }}">
        <div class="col-12 mb-2" data-testid="includedKept">{{ $row['name'] ?? '—' }}{{ $rowType === IncludedUnitType::Plan ? '' : ' ('.strtolower(IncludedWords::typeLabel($rowType)).')' }}, {{ IncludedWords::units((int) $row['units']) }}</div>
    @else
        <div class="col-sm-4">
            <x-field :field="ItemInput::INCLUDED.'.'.$place.'.'.ItemInput::TYPE" :name="$name.'['.ItemInput::TYPE.']'" :id="$rowId.'-type'" label="Type" type="select" testid="includedType" :disabled="$choices === null"
                     :hint="$deniedWords !== [] ? implode(' ', $deniedWords) : null">
                @foreach (IncludedUnitType::cases() as $type)
                    <option value="{{ $type->value }}" @selected($type === $rowType) @disabled($included[$type->value]['choices'] === null)>{{ IncludedWords::typeLabel($type) }}</option>
                @endforeach
            </x-field>
        </div>
        @foreach ($listable as $type)
            @php
                $field = ItemInput::idField($type->value);
                $own = $type === $rowType ? $row['id'] : '';
                $records = $included[$type->value]['choices'] ?? [];
                $label = IncludedWords::typeLabel($type);
            @endphp
            <div class="col-sm-5" data-mh-shown-when="{{ $name }}[{{ ItemInput::TYPE }}]:{{ $type->value }}" data-testid="includedChoice">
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
            </div>
        @endforeach
        <div class="col-sm-3">
            <x-field :field="ItemInput::INCLUDED.'.'.$place.'.'.ItemInput::UNITS" :name="$name.'['.ItemInput::UNITS.']'" :id="$rowId.'-units'" label="Units" type="number" min="1" step="1" :value="$row['units']" autocomplete="off" :disabled="$choices === null" />
        </div>
    @endif
</div>
