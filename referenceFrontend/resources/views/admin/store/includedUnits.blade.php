{{--
    The item form's fieldset "Included with plans" (admin.store.form, SVC-11): the units of an item with
    numbered units that a plan includes without charge. One row for each row the item has, as readItem gives
    them, and one empty row under "Add a plan"; more rows are had by saving and opening the form again, as
    the prices are. A plan's row has Plan, a choice of the plans $plans holds (listPlans), with the row's own
    plan added by its name from the item's answer where the list lacks it, Units, a whole number from 1, and
    Delete. A row of another type is drawn read only with its record's name and its units, and is sent as it
    is, so a save keeps it. Where the plans could not be read ($plansRefusal) the refusal is drawn in the
    fieldset, the rows keep their own plan alone and no row is added. Saving sends every row whole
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
    $planNames = [];
    foreach ($plans ?? [] as $plan) {
        $planNames[$plan->id] = $plan->name;
    }
    $includedFaults = [];
    foreach ($faults->refusalFor($form)?->fields ?? [] as $field => $words) {
        if ($field === ItemInput::INCLUDED || str_starts_with((string) $field, ItemInput::INCLUDED.'.')) {
            $includedFaults[$words] = $words;
        }
    }
@endphp
<fieldset class="mb-3" data-testid="includedField" @if ($item === null) data-mh-shown-when="numbered:1" @endif>
    <legend class="form-label">Included with plans</legend>
    <input type="hidden" name="{{ ItemInput::INCLUDED_DRAWN }}" value="1">
    @foreach ($includedFaults as $words)
        <div class="invalid-feedback d-block mb-2" data-testid="includedFault">{{ $words }}</div>
    @endforeach
    @if ($plansRefusal !== null)
        <x-refusal :refusal="$plansRefusal" />
    @endif
    @foreach ($includedRows as $place => $row)
        @php
            $rowId = $form.'-included-'.$place;
            $name = ItemInput::INCLUDED.'['.$place.']';
            $isPlan = $row['type'] === IncludedUnitType::Plan->value;
            $empty = $row['id'] === '';
        @endphp
        @if ($isPlan && $empty && $plans === null)
            @continue
        @endif
        @if ($isPlan && $empty)
            <div class="form-label mt-2" data-testid="addPlan">Add a plan</div>
        @endif
        <div class="row g-2 align-items-end mb-2" data-testid="includedRow">
            <input type="hidden" name="{{ $name }}[{{ ItemInput::TYPE }}]" value="{{ $row['type'] }}">
            @if ($isPlan)
                <div class="col-sm-6">
                    <label class="form-label" for="{{ $rowId }}-plan">Plan</label>
                    <select class="form-select" id="{{ $rowId }}-plan" name="{{ $name }}[{{ ItemInput::PLAN_ID }}]">
                        @if ($empty)
                            <option value="" selected>Choose a plan</option>
                        @elseif (! isset($planNames[$row['id']]))
                            <option value="{{ $row['id'] }}" selected>{{ $row['name'] ?? '—' }}</option>
                        @endif
                        @foreach ($planNames as $planId => $planName)
                            <option value="{{ $planId }}" @selected($row['id'] === $planId)>{{ $planName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-3">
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
                <input type="hidden" name="{{ $name }}[{{ ItemInput::idField($row['type']) }}]" value="{{ $row['id'] }}">
                <input type="hidden" name="{{ $name }}[{{ ItemInput::UNITS }}]" value="{{ $row['units'] }}">
                <div class="col-12" data-testid="includedKept">{{ $row['name'] ?? '—' }}, {{ IncludedWords::units((int) $row['units']) }}</div>
            @endif
        </div>
    @endforeach
</fieldset>
