{{--
    The item form's fieldset "Included with" (admin.store.form, SVC-11): the units of an item with numbered
    units that a plan, a role or a certification includes without charge. One row for each row the item has,
    as readItem gives them, and one empty row under "Add another"; more rows are had by saving and opening the
    form again, as the prices are. A row has Type (Plan, Role, Certification), then a choice of that type's
    records as $included holds them (App\Http\Controllers\Admin\Store\ShowItemForm: listPlans, listRoles,
    listCertifications), with the row's own record added by its name from the item's answer where the list
    lacks it, then Units, a whole number from 1, and Delete. formFits.js shows only the choice of records the
    row's Type takes (data-mh-shown-when); with script off every choice shows, and the frontend sends only the
    one its Type names. A type whose records the person may not list is drawn disabled in Type, with its
    sentence under it (IncludedWords::cannotSee); a list the API refused is drawn disabled too, with its
    refusal in the fieldset. A row already there of such a type is drawn read only with its record's name and
    its units, and is sent as it is, so a save keeps it. Saving sends every row whole
    (App\Http\Controllers\Admin\Store\ItemInput): the field ItemInput::INCLUDED_DRAWN says the form drew
    the rows, so a save with every row deleted sends none. For a new item it is shown only while it has
    numbered units (data-mh-shown-when, public/assets/formFits.js). What the server or the form refused of
    the rows is drawn in the fieldset, in its words.
--}}
@use('App\ApiClient\IncludedUnitType')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Support\Admin\IncludedWords')
@php
    $includedRows = ItemInput::includedRows($item, $typed && is_array(old(ItemInput::INCLUDED)) ? old(ItemInput::INCLUDED) : null, $typed);
    $listable = array_values(array_filter(IncludedUnitType::cases(), static fn (IncludedUnitType $type): bool => $included[$type->value]['choices'] !== null));
    $deniedWords = [];
    foreach (IncludedUnitType::cases() as $type) {
        if ($included[$type->value]['denied']) {
            $deniedWords[] = IncludedWords::cannotSee($type);
        }
    }
    $includedFaults = [];
    foreach ($faults->refusalFor($form)?->fields ?? [] as $field => $words) {
        if ($field === ItemInput::INCLUDED || str_starts_with((string) $field, ItemInput::INCLUDED.'.')) {
            $includedFaults[$words] = $words;
        }
    }
@endphp
<fieldset class="mb-3" data-testid="includedField" @if ($item === null) data-mh-shown-when="numbered:1" @endif>
    <legend class="form-label">Included with</legend>
    <input type="hidden" name="{{ ItemInput::INCLUDED_DRAWN }}" value="1">
    @foreach ($includedFaults as $words)
        <div class="invalid-feedback d-block mb-2" data-testid="includedFault">{{ $words }}</div>
    @endforeach
    @foreach (IncludedUnitType::cases() as $type)
        @if ($included[$type->value]['refusal'] !== null)
            <x-refusal :refusal="$included[$type->value]['refusal']" />
        @endif
    @endforeach
    @foreach ($includedRows as $place => $row)
        @php
            $rowId = $form.'-included-'.$place;
            $name = ItemInput::INCLUDED.'['.$place.']';
            $empty = $row['id'] === '' && $row['units'] === '';
            $rowType = IncludedUnitType::from($row['type']);
            if ($empty && $listable !== [] && ! in_array($rowType, $listable, true)) {
                $rowType = $listable[0];
            }
            $choices = $included[$rowType->value]['choices'];
        @endphp
        @if ($empty && $listable === [])
            @continue
        @endif
        @if ($empty)
            <div class="form-label mt-2" data-testid="addIncluded">Add another</div>
        @endif
        <div class="row g-2 align-items-end mb-2" data-testid="includedRow">
            @if ($choices !== null)
                <div class="col-sm-3">
                    <label class="form-label" for="{{ $rowId }}-type">Type</label>
                    <select class="form-select" id="{{ $rowId }}-type" name="{{ $name }}[{{ ItemInput::TYPE }}]" data-testid="includedType"
                            @if ($deniedWords !== []) aria-describedby="{{ $rowId }}-type-hint" @endif>
                        @foreach (IncludedUnitType::cases() as $type)
                            <option value="{{ $type->value }}" @selected($type === $rowType) @disabled($included[$type->value]['choices'] === null)>{{ IncludedWords::typeLabel($type) }}</option>
                        @endforeach
                    </select>
                    @if ($deniedWords !== [])
                        <div class="form-hint" id="{{ $rowId }}-type-hint" data-testid="includedTypeDenied">{{ implode(' ', $deniedWords) }}</div>
                    @endif
                </div>
                @foreach ($listable as $type)
                    @php
                        $field = ItemInput::idField($type->value);
                        $own = $type === $rowType ? $row['id'] : '';
                        $records = $included[$type->value]['choices'] ?? [];
                        $label = IncludedWords::typeLabel($type);
                    @endphp
                    <div class="col-sm-4" data-mh-shown-when="{{ $name }}[{{ ItemInput::TYPE }}]:{{ $type->value }}" data-testid="includedChoice">
                        <label class="form-label" for="{{ $rowId }}-{{ $field }}">{{ $label }}</label>
                        <select class="form-select" id="{{ $rowId }}-{{ $field }}" name="{{ $name }}[{{ $field }}]">
                            @if ($own === '')
                                <option value="" selected>Choose a {{ strtolower($label) }}</option>
                            @elseif (! isset($records[$own]))
                                <option value="{{ $own }}" selected>{{ $row['name'] ?? '—' }}</option>
                            @endif
                            @foreach ($records as $recordId => $recordName)
                                <option value="{{ $recordId }}" @selected($own === (string) $recordId)>{{ $recordName }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="col-sm-2">
                    <label class="form-label" for="{{ $rowId }}-units">Units</label>
                    <input class="form-control" type="number" min="1" step="1" id="{{ $rowId }}-units" name="{{ $name }}[{{ ItemInput::UNITS }}]" value="{{ $row['units'] }}" autocomplete="off">
                </div>
                <div class="col-sm-3 mb-2">
                    @unless ($empty)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ $name }}[{{ ItemInput::DELETE }}]" value="1" @checked($row['delete'])>
                            <span class="form-check-label">Delete</span>
                        </label>
                    @endunless
                </div>
            @else
                <input type="hidden" name="{{ $name }}[{{ ItemInput::TYPE }}]" value="{{ $rowType->value }}">
                <input type="hidden" name="{{ $name }}[{{ ItemInput::idField($rowType->value) }}]" value="{{ $row['id'] }}">
                <input type="hidden" name="{{ $name }}[{{ ItemInput::UNITS }}]" value="{{ $row['units'] }}">
                <div class="col-12" data-testid="includedKept">{{ $row['name'] ?? '—' }}{{ $rowType === IncludedUnitType::Plan ? '' : ' ('.strtolower(IncludedWords::typeLabel($rowType)).')' }}, {{ IncludedWords::units((int) $row['units']) }}</div>
            @endif
        </div>
    @endforeach
</fieldset>
