{{--
    One row of the item page's prices (admin.store.show, drawn by <x-repeater> as a table): its term, its
    amount and Any amount, each in a cell of its own, and Remove ($remove) last. Any amount is for a donation
    alone, and One time for an item with no numbered units alone: on an item edited, the one that does not fit
    is drawn disabled, Any amount with the words that say why; on a new item each is disabled as the choice
    of donation or of numbered units is made (<x-fits>), drawn by $donationCurrent and $numberedCurrent, the
    choices as the form is drawn ('1' or '0'). $place is the row's place, or App\Support\Kit\Repeater::PLACE
    in the template of an empty row; $row its values (`term`, `amount`, `any`); $terms the terms the item may
    be offered on; $item the item edited, or null for a new one; a fault the refusal names on the row's term
    or amount is drawn under it in its cell, and the prices' own fault ($pricesFault) marks every term.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Support\Admin\StoreWords')
@php
    $rowId = $form.'-prices-'.$place;
@endphp
<tr>
    <td>
        <x-field :form="$form" :faults="$faults" :field="ItemInput::PRICES.'.'.$place.'.'.ItemInput::TERM" :name="ItemInput::PRICES.'['.$place.']['.ItemInput::TERM.']'" :id="$rowId.'-term'" label="Term" type="select" width="medium"
                 :class="$pricesFault !== null ? 'is-invalid' : ''">
            @foreach ($terms as $term)
                <x-fits as="option" :value="$term->value" :selected="$row['term'] === $term->value" :enabled-when="$item === null && $term === ItemPriceTerm::Once ? 'numbered:0' : null" :current="$numberedCurrent" :disabled="$item !== null && $item->numbered && $term === ItemPriceTerm::Once">{{ StoreWords::term($term) }}</x-fits>
            @endforeach
        </x-field>
    </td>
    <td><x-field :form="$form" :faults="$faults" :field="ItemInput::PRICES.'.'.$place.'.'.ItemInput::AMOUNT" :name="ItemInput::PRICES.'['.$place.']['.ItemInput::AMOUNT.']'" label="Amount" width="short" :value="$row['amount'] === '' || $row['any'] ? '' : $row['amount']" autocomplete="off" /></td>
    <td>
        <x-fits as="fieldset" class="mb-3" :enabled-when="$item === null ? 'donation:1' : null" :current="$donationCurrent" :disabled="$item !== null && ! $item->donation" data-testid="anyAmount">
            <x-field :form="$form" :faults="$faults" :field="ItemInput::PRICES.'.'.$place.'.'.ItemInput::ANY_AMOUNT" :name="ItemInput::PRICES.'['.$place.']['.ItemInput::ANY_AMOUNT.']'" :label="StoreWords::ANY_AMOUNT" type="checkbox"
                     :checked="$row['any']" :aria-describedby="$item === null || ! $item->donation ? $rowId.'-anyAmountWhy' : null" />
            @if ($item === null || ! $item->donation)
                <x-fits.words class="form-hint" id="{{ $rowId }}-anyAmountWhy">{{ StoreWords::ANY_AMOUNT_DONATION_ONLY }}</x-fits.words>
            @endif
        </x-fits>
    </td>
    {{ $remove }}
</tr>
