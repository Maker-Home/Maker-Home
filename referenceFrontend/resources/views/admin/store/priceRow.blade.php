{{--
    One row of the item form's prices (admin.store.form, drawn by <x-repeater>): its term, its amount, and
    for a donation, or a new item while it is one (data-mh-shown-when, public/assets/formFits.js), Any
    amount. $place is the row's place, or App\Support\Kit\Repeater::PLACE in the template of an empty row;
    $row its values (`term`, `amount`, `any`); $terms the terms the item may be offered on; $item the item
    edited, or null for a new one; a fault the refusal names on the row's term or amount is drawn on it,
    and the prices' own fault ($pricesFault) marks every term.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Support\Admin\StoreWords')
@php
    $rowId = $form.'-prices-'.$place;
    $termFault = $faults->fieldFor($form, ItemInput::PRICES.'.'.$place.'.'.ItemInput::TERM);
@endphp
<div class="row g-2 align-items-end">
    <div class="col-sm-5">
        <label class="form-label" for="{{ $rowId }}-term">Term</label>
        <select @class(['form-select', 'is-invalid' => $termFault !== null || $pricesFault !== null]) id="{{ $rowId }}-term" name="{{ ItemInput::PRICES }}[{{ $place }}][{{ ItemInput::TERM }}]">
            @foreach ($terms as $term)
                <option value="{{ $term->value }}" @selected($row['term'] === $term->value) @if ($item === null && $term === ItemPriceTerm::Once) data-mh-shown-when="numbered:0" @endif>{{ StoreWords::term($term) }}</option>
            @endforeach
        </select>
        @if ($termFault !== null)
            <div class="invalid-feedback">{{ $termFault }}</div>
        @endif
    </div>
    <div class="col-sm-4">
        @include('admin.shared.field', ['form' => $form, 'field' => ItemInput::PRICES.'.'.$place.'.'.ItemInput::AMOUNT,
            'name' => ItemInput::PRICES.'['.$place.']['.ItemInput::AMOUNT.']', 'label' => 'Amount', 'autocomplete' => 'off', 'value' => $row['amount'] === '' || $row['any'] ? '' : $row['amount']])
    </div>
    @if ($item === null || $item->donation)
        <div class="col-sm-3 mb-3">
            <label class="form-check" @if ($item === null) data-mh-shown-when="donation:1" @endif>
                <input class="form-check-input" type="checkbox" name="{{ ItemInput::PRICES }}[{{ $place }}][{{ ItemInput::ANY_AMOUNT }}]" value="1" @checked($row['any'])>
                <span class="form-check-label">{{ StoreWords::ANY_AMOUNT }}</span>
            </label>
        </div>
    @endif
</div>
