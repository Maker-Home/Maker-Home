{{--
    The form that adds an item or edits one (App\Http\Controllers\Admin\Store\ShowItemForm, SVC-1, SVC-3,
    SVC-11, POR-20, PAY-18). $item is the item edited, or null for a new one; $classes the tax classes where
    at least one is taxed, an empty list where the person may not read them, or null, with $classesRefusal
    where they could not be read; the tax class and who advised it are drawn disabled, with the kit's
    sentence, where the person may not set it ($mayTax). It is a full-width form: on a desktop the item
    stands on the left and its prices and what includes its units on the right, and on a phone or a narrow
    window one under the other. The item: the name, the description, whether it is a donation (a new one
    alone), who can buy it, whether it has numbered units (a new one alone, with a line that says what that
    is), the grace in days (with a line that says what it is), the tax class with who advised it (not for a
    donation), and whether it is offered in the Store. Its prices: one row for each price the item has, or
    one empty row for a new one, each a term, an amount or, for a donation, Any amount, with Remove, and
    "+ Add price" under them (<x-repeater>, admin.store.priceRow; every item, a donation or not, may be
    offered one time, monthly and yearly, a term more than once at different amounts, and an item with
    numbered units monthly and yearly alone, as a unit is held for a term; an empty row is ignored); then,
    for an item with numbered units, the plans, roles and certifications that include its units without
    charge (admin.store.includedUnits). Each field is named as App\Http\Controllers\Admin\Store\ItemInput
    reads it. A field that does not fit the choice of donation or of numbered units is hidden by
    formFits.js (data-mh-shown-when), which this page loads, as do the pages that open it in a modal (the
    list and the item's page); with script off every field shows and the server judges. After a refusal,
    or a press of Add or Remove with script off, the form is drawn with what was typed. An edit carries the
    item's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page
    (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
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
    $rows = [];
    if ($typed) {
        foreach ((array) old(ItemInput::PRICES, []) as $place => $typedRow) {
            $typedRow = is_array($typedRow) ? $typedRow : [];
            $rows[(int) $place] = [
                'term' => is_string($typedRow[ItemInput::TERM] ?? null) ? $typedRow[ItemInput::TERM] : '',
                'amount' => is_string($typedRow[ItemInput::AMOUNT] ?? null) ? $typedRow[ItemInput::AMOUNT] : '',
                'any' => ($typedRow[ItemInput::ANY_AMOUNT] ?? null) === '1',
            ];
        }
    } else {
        foreach ($item?->prices ?? [] as $price) {
            if ($price->offered) {
                $rows[] = ['term' => $price->term instanceof \BackedEnum ? $price->term->value : $price->term,
                    'amount' => $price->price === null ? '' : MoneyAmount::typed($price->price->amount, $price->price->currency), 'any' => $price->price === null];
            }
        }
    }
    $pricesFault = $faults->fieldFor($form, ItemInput::PRICES);
    $takenBy = $item === null ? ItemTakenBy::MembersInGoodStanding->value : ($item->takenBy instanceof \BackedEnum ? $item->takenBy->value : $item->takenBy);
    $takenBy = $typed ? old('takenBy', $takenBy) : $takenBy;
    $offered = $typed ? old('offered') === '1' : ($item?->offered ?? true);
    $donation = $item?->donation ?? ($typed && old('donation') === '1');
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $hintNumbered = $form.'-numberedHint';
    $terms = $item !== null && $item->numbered ? [ItemPriceTerm::Monthly, ItemPriceTerm::Yearly] : ItemPriceTerm::cases();
    $chosenClass = $typed ? (string) old(SaveItem::TAX_CLASS, '') : ($item?->taxClassKey ?? '');
    $yesNo = ['0' => 'No', '1' => 'Yes'];
@endphp
<x-layouts.admin :title="$title" width="full">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="item" testid="itemForm" save="Save" width="full" :method="$item === null ? 'post' : 'patch'"
                  :back="$item === null ? route('admin.store.index') : route('admin.store.show', ['itemId' => $item->id])"
                  :action="$item === null ? route('admin.store.add') : route('admin.store.change', ['itemId' => $item->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $item?->etag)">
        <div data-testid="itemFacts">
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
                <fieldset class="mb-3" data-mh-shown-when="donation:0" data-testid="numberedField" aria-describedby="{{ $hintNumbered }}">
                    <legend class="form-label">Numbered units</legend>
                    @foreach ($yesNo as $value => $label)
                        <label class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="numbered" value="{{ $value }}" @checked(($numbered ? '1' : '0') === (string) $value)>
                            <span class="form-check-label">{{ $label }}</span>
                        </label>
                    @endforeach
                    <div class="form-hint" id="{{ $hintNumbered }}">{{ StoreWords::NUMBERED_HINT }}</div>
                    @if ($faults->fieldFor($form, 'numbered') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'numbered') }}</div>
                    @endif
                </fieldset>
            @endif
            @include('admin.shared.field', ['form' => $form, 'field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'value' => $graceDays, 'hint' => StoreWords::GRACE_HINT])
            @if ($classesRefusal !== null)
                <x-refusal :refusal="$classesRefusal" />
            @elseif ($classes !== null)
                <div @if ($item === null) data-mh-shown-when="donation:0" @endif data-testid="taxClassField">
                    <div class="mb-3">
                        <label class="form-label" for="{{ $form }}-taxClassKey">Tax class</label>
                        @php($taxHint = $mayTax ? null : \App\Support\Kit\NoPermission::WORDS)
                        <select @class(['form-select', 'is-invalid' => $faults->fieldFor($form, SaveItem::TAX_CLASS) !== null]) id="{{ $form }}-taxClassKey" name="{{ SaveItem::TAX_CLASS }}" data-testid="taxClass" {{ $mayTax ? '' : 'disabled' }} @if ($taxHint !== null) aria-describedby="{{ $form }}-taxClassKeyHint" @endif>
                            @if ($classes !== [] || $chosenClass === '')
                                <option value="" @selected($chosenClass === '')>Default</option>
                            @endif
                            @foreach ($classes as $class)
                                <option value="{{ $class->key }}" @selected($chosenClass === $class->key)>{{ $class->name }}{{ $class->taxed ? '' : ' (not taxed)' }}</option>
                            @endforeach
                        </select>
                        @if ($taxHint !== null)
                            <div class="form-hint" id="{{ $form }}-taxClassKeyHint">{{ $taxHint }}</div>
                        @endif
                        @if ($faults->fieldFor($form, SaveItem::TAX_CLASS) !== null)
                            <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, SaveItem::TAX_CLASS) }}</div>
                        @endif
                    </div>
                    @include('admin.shared.field', ['form' => $form, 'field' => SaveItem::ADVISED_BY, 'name' => SaveItem::ADVISED_BY, 'label' => 'Who advised this tax class', 'autocomplete' => 'off', 'value' => '', 'noPermission' => ! $mayTax])
                </div>
            @endif
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="offered" value="1" @checked($offered)>
                <span class="form-check-label">Offered in the Store</span>
            </label>
        </div>
        <div data-testid="itemPrices">
            <fieldset class="mb-3" data-testid="pricesField">
                <legend class="form-label">Prices</legend>
                @if ($pricesFault !== null)
                    <div class="invalid-feedback d-block mb-2" id="{{ $form }}-prices-error">{{ $pricesFault }}</div>
                @endif
                <x-repeater :name="ItemInput::PRICES" thing="price" :rows="$rows" :blank="['term' => '', 'amount' => '', 'any' => false]" row="admin.store.priceRow" testid="priceRow"
                            :with="['form' => $form, 'faults' => $faults, 'terms' => $terms, 'item' => $item, 'pricesFault' => $pricesFault]" />
            </fieldset>
            @if ($item === null || $item->numbered)
                @include('admin.store.includedUnits')
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
