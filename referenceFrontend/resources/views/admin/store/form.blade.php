{{--
    The form that adds an item or edits one (App\Http\Controllers\Admin\Store\ShowItemForm, SVC-1, SVC-3,
    POR-20, PAY-18). $item is the item edited, or null for a new one; $currency the organization's
    currency, every amount's, or null where it could not be read; $classes the tax classes where the person
    may set one, or null, with $classesRefusal where they could not be read. In order: the name, the
    description, whether it is a donation (a new one alone), who can buy it, whether it has numbered units (a
    new one alone), a price for each term with its amount or, for a donation, Any amount (a donation is given
    once or monthly, any other item by the month or the year), the grace in days,
    the tax class with on whose advice (not for a donation), and whether it is offered in the Store. Each
    field is named as App\Http\Controllers\Admin\Store\ItemInput reads it. A field that does not fit the
    choice of donation is hidden by formFits.js (data-mh-shown-when); with script off every field shows and
    the server judges. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a
    page of its own with script off.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\ApiClient\ItemTakenBy')
@use('App\Http\Controllers\Admin\Store\ItemInput')
@use('App\Http\Controllers\Admin\Store\SaveItem')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\StoreWords')
@php
    $form = SaveItem::FORM;
    $title = $item === null ? 'New item' : 'Edit '.$item->name;
    $typed = $faults->form === $form;
    $amounts = [];
    $any = [];
    foreach ($item?->prices ?? [] as $price) {
        $term = $price->term instanceof \BackedEnum ? $price->term->value : $price->term;
        if ($price->offered && $price->price !== null) {
            $amounts[$term] = MoneyAmount::typed($price->price->amount, $price->price->currency);
        } elseif ($price->offered) {
            $any[$term] = true;
        }
    }
    $takenBy = $item === null ? ItemTakenBy::MembersInGoodStanding->value : ($item->takenBy instanceof \BackedEnum ? $item->takenBy->value : $item->takenBy);
    $takenBy = $typed ? old('takenBy', $takenBy) : $takenBy;
    $offered = $typed ? old('offered') === '1' : ($item?->offered ?? true);
    $donation = $item?->donation ?? ($typed && old('donation') === '1');
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $terms = match (true) {
        $item === null => ItemPriceTerm::cases(),
        $item->donation => [ItemPriceTerm::Once, ItemPriceTerm::Monthly],
        default => [ItemPriceTerm::Monthly, ItemPriceTerm::Yearly],
    };
    $chosenClass = $typed ? (string) old(SaveItem::TAX_CLASS, '') : ($item?->taxClassKey ?? '');
    $yesNo = ['0' => 'No', '1' => 'Yes'];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="item" testid="itemForm" save="Save" :method="$item === null ? 'post' : 'patch'"
                  :back="$item === null ? route('admin.store.index') : route('admin.store.show', ['itemId' => $item->id])"
                  :action="$item === null ? route('admin.store.add') : route('admin.store.change', ['itemId' => $item->id])"
                  :refusal="$faults->refusalFor($form)">
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $item?->name])
        @include('admin.shared.field', ['form' => $form, 'field' => 'description', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'value' => $item?->description])
        @if ($item === null)
            <fieldset class="mb-3" data-testid="donationField">
                <legend class="form-label">This is a donation</legend>
                @foreach ($yesNo as $value => $label)
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="donation" value="{{ $value }}" @checked(($donation ? '1' : '0') === (string) $value)>
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                @if ($faults->fieldFor($form, 'donation') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'donation') }}</div>
                @endif
            </fieldset>
        @endif
        <fieldset class="mb-3">
            <legend class="form-label required">Who can buy it</legend>
            @foreach (ItemTakenBy::cases() as $case)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'takenBy') !== null]) type="radio" name="takenBy" value="{{ $case->value }}" required @checked($takenBy === $case->value)>
                    <span class="form-check-label">{{ StoreWords::buyer($case) }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'takenBy') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'takenBy') }}</div>
            @endif
        </fieldset>
        @if ($item === null)
            <fieldset class="mb-3" data-mh-shown-when="donation:0" data-testid="numberedField">
                <legend class="form-label">Numbered units</legend>
                @foreach ($yesNo as $value => $label)
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="numbered" value="{{ $value }}" @checked(($numbered ? '1' : '0') === (string) $value)>
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                @if ($faults->fieldFor($form, 'numbered') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'numbered') }}</div>
                @endif
            </fieldset>
        @endif
        <fieldset class="mb-3" data-testid="pricesField">
            <legend class="form-label">Prices{{ $currency !== null ? ', in '.$currency : '' }}</legend>
            @foreach ($terms as $place => $term)
                @php
                    $anyTicked = $typed ? old(ItemInput::ANY_AMOUNT.'.'.$term->value) === '1' : isset($any[$term->value]);
                    $anyId = $form.'-anyAmount-'.$term->value;
                @endphp
                <fieldset class="mb-2" data-testid="price-{{ $term->value }}" @if ($item === null && $term === ItemPriceTerm::Once) data-mh-shown-when="donation:1" @elseif ($item === null && $term === ItemPriceTerm::Yearly) data-mh-shown-when="donation:0" @endif>
                    <legend class="fw-bold fs-5 mb-1">{{ StoreWords::term($term) }}</legend>
                    @include('admin.shared.field', ['form' => $form, 'field' => ItemInput::PRICE.'.'.$term->value, 'apiField' => $place === 0 && $faults->fieldFor($form, 'prices') !== null ? 'prices' : null,
                        'name' => ItemInput::PRICE.'['.$term->value.']', 'label' => 'Amount', 'autocomplete' => 'off', 'value' => $amounts[$term->value] ?? ''])
                    @if ($item === null || $item->donation)
                        <label class="form-check" @if ($item === null) data-mh-shown-when="donation:1" @endif>
                            <input class="form-check-input" type="checkbox" id="{{ $anyId }}" name="{{ ItemInput::ANY_AMOUNT }}[{{ $term->value }}]" value="1" @checked($anyTicked)>
                            <span class="form-check-label">{{ StoreWords::ANY_AMOUNT }}</span>
                        </label>
                    @endif
                </fieldset>
            @endforeach
        </fieldset>
        @include('admin.shared.field', ['form' => $form, 'field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'value' => $graceDays])
        @if ($classesRefusal !== null)
            <x-refusal :refusal="$classesRefusal" />
        @elseif ($classes !== null)
            <div @if ($item === null) data-mh-shown-when="donation:0" @endif data-testid="taxClassField">
                <div class="mb-3">
                    <label class="form-label" for="{{ $form }}-taxClassKey">Tax class</label>
                    <select @class(['form-select', 'is-invalid' => $faults->fieldFor($form, SaveItem::TAX_CLASS) !== null]) id="{{ $form }}-taxClassKey" name="{{ SaveItem::TAX_CLASS }}">
                        <option value="" @selected($chosenClass === '')>Default</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->key }}" @selected($chosenClass === $class->key)>{{ $class->name }}{{ $class->taxed ? '' : ' (not taxed)' }}</option>
                        @endforeach
                    </select>
                    @if ($faults->fieldFor($form, SaveItem::TAX_CLASS) !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, SaveItem::TAX_CLASS) }}</div>
                    @endif
                </div>
                @include('admin.shared.field', ['form' => $form, 'field' => SaveItem::ADVISED_BY, 'name' => SaveItem::ADVISED_BY, 'label' => 'Advised by', 'autocomplete' => 'off', 'value' => ''])
            </div>
        @endif
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="offered" value="1" @checked($offered)>
            <span class="form-check-label">Offered in the Store</span>
        </label>
    </x-modal-page>
</x-layouts.admin>
