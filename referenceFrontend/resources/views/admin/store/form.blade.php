{{--
    The form that adds an item or edits one (App\Http\Controllers\Admin\Store\ShowItemForm, SVC-1, SVC-3,
    SVC-11, POR-20, PAY-18). $item is the item edited, or null for a new one; $classes the tax classes where
    at least one is taxed, an empty list where the person may not read them, or null, with $classesRefusal
    where they could not be read; the tax class and who advised it are drawn disabled, with the kit's
    sentence, where the person may not set it ($mayTax). It is a full-width form: on a desktop the item
    stands on the left and its prices and what includes its units on the right, and on a phone or a narrow
    window one under the other. The item: the name, the description, whether it is a donation, who can buy
    it, whether it has numbered units, the grace in days, the tax class with who advised it, whether it
    is offered in the Store and whether the Store shows it (SVC-13), each choice with a line that says what it does (App\Support\Admin\StoreWords).
    Its prices: one row for each price the item has, or one empty row for a new one, each a term, an amount
    and Any amount, with Remove, and "+ Add price" under them (<x-repeater>, admin.store.priceRow; every
    item, a donation or not, may be offered one time, monthly and yearly, a term more than once at
    different amounts, and an item with numbered units monthly and yearly alone, as a unit is held for a
    term; an empty row is ignored); then the plans, roles and certifications that include its numbered
    units without charge (admin.store.includedUnits). Each field is named as
    App\Http\Controllers\Admin\Store\ItemInput reads it. A field that does not fit the item is drawn
    disabled, never hidden, with a few words that say why, and is not sent: of an item edited, whether it
    is a donation and whether it has numbered units, which are set when it is made; of a donation, its
    numbered units and its tax class; of an item that is no donation, Any amount; of an item with numbered
    units, One time; and of one without, Included with. On a new item the choices of donation and of
    numbered units decide it as they are made, by formFits.js (data-mh-enabled-when), which this page
    loads, as do the pages that open it in a modal (the list and the item's page); with script off every
    field is enabled and the server judges. After a refusal,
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
    $shown = $typed ? old(ItemInput::SHOWN_IN_STORE) === '1' : ($item?->shownInStore ?? true);
    $donation = $item?->donation ?? ($typed && old('donation') === '1');
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $hintNumbered = $form.'-numberedHint';
    $hintDonation = $form.'-donationHint';
    $setWhenMade = $form.'-setWhenMade';
    $chosenDonation = $item?->donation ?? $donation;
    $chosenNumbered = $item?->numbered ?? $numbered;
    $terms = ItemPriceTerm::cases();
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
            <x-field :form="$form" :faults="$faults" field="name" label="Name" :value="$item?->name" required autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$item?->description" />
            <fieldset class="mb-3" data-testid="donationField" @disabled($item !== null) aria-describedby="{{ $hintDonation }}{{ $item === null ? '' : ' '.$setWhenMade.'-donation' }}">
                <legend class="form-label">This is a donation</legend>
                @foreach ($yesNo as $value => $label)
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="donation" value="{{ $value }}" @checked(($chosenDonation ? '1' : '0') === (string) $value)>
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                <div class="form-hint" id="{{ $hintDonation }}">{{ StoreWords::DONATION_HINT }}</div>
                @if ($item !== null)
                    <div class="form-hint" id="{{ $setWhenMade }}-donation" data-testid="donationSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                @endif
                @if ($faults->fieldFor($form, 'donation') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'donation') }}</div>
                @endif
            </fieldset>
            <fieldset class="mb-3">
                <legend class="form-label required">Who can buy it</legend>
                @foreach (ItemTakenBy::cases() as $case)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'takenBy') !== null]) type="radio" name="takenBy" value="{{ $case->value }}" required @checked($takenBy === $case->value)>
                        <span class="form-check-label">{{ StoreWords::buyerChoice($case) }}</span>
                    </label>
                @endforeach
                @if ($faults->fieldFor($form, 'takenBy') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'takenBy') }}</div>
                @endif
            </fieldset>
            <fieldset class="mb-3" @if ($item === null) data-mh-enabled-when="donation:0" @endif data-testid="numberedField" @disabled($item !== null)
                      aria-describedby="{{ $hintNumbered }} {{ $item === null ? $form.'-numberedDonation' : $setWhenMade.'-numbered' }}">
                <legend class="form-label">Numbered units</legend>
                @foreach ($yesNo as $value => $label)
                    <label class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="numbered" value="{{ $value }}" @checked(($chosenNumbered ? '1' : '0') === (string) $value)>
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                <div class="form-hint" id="{{ $hintNumbered }}">{{ StoreWords::NUMBERED_HINT }}</div>
                @if ($item === null)
                    <div class="form-hint" id="{{ $form }}-numberedDonation" data-mh-disabled-words hidden data-testid="numberedDonation">{{ StoreWords::NO_UNITS_FOR_DONATION }}</div>
                @else
                    <div class="form-hint" id="{{ $setWhenMade }}-numbered" data-testid="numberedSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                @endif
                @if ($faults->fieldFor($form, 'numbered') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'numbered') }}</div>
                @endif
            </fieldset>
            <x-field :form="$form" :faults="$faults" field="gracePeriodDays" label="Grace period, in days" type="number" :value="$graceDays" required :hint="StoreWords::GRACE_HINT" api-field="gracePeriodSeconds" />
            @if ($classesRefusal !== null)
                <x-refusal :refusal="$classesRefusal" />
            @elseif ($classes !== null)
                <fieldset @if ($item === null) data-mh-enabled-when="donation:0" @endif @disabled($item?->donation === true) data-testid="taxClassField">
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
                    <x-field :form="$form" :faults="$faults" :field="SaveItem::ADVISED_BY" :name="SaveItem::ADVISED_BY" label="Who advised this tax class" value="" autocomplete="off" :no-permission="! $mayTax" />
                    @if ($item === null || $item->donation)
                        <div class="form-hint mb-3" data-mh-disabled-words @if ($item === null) hidden @endif data-testid="taxClassDonation">{{ StoreWords::DONATION_TAX }}</div>
                    @endif
                </fieldset>
            @endif
            <div class="mb-3">
                <label class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" name="offered" value="1" @checked($offered) aria-describedby="{{ $form }}-offeredHint">
                    <span class="form-check-label">Offered in the Store</span>
                </label>
                <div class="form-hint" id="{{ $form }}-offeredHint">{{ StoreWords::OFFERED_HINT }}</div>
            </div>
            <div class="mb-3" data-testid="shownInStoreField">
                <label class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" name="{{ ItemInput::SHOWN_IN_STORE }}" value="1" @checked($shown) aria-describedby="{{ $form }}-shownInStoreHint">
                    <span class="form-check-label">Shown in the Store</span>
                </label>
                <div class="form-hint" id="{{ $form }}-shownInStoreHint">{{ StoreWords::SHOWN_IN_STORE_HINT }}</div>
            </div>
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
            @else
                <fieldset class="mb-3" data-testid="includedField" disabled aria-describedby="{{ $form }}-includedNumbered">
                    <legend class="form-label">Included with</legend>
                    <div class="form-hint" id="{{ $form }}-includedNumbered" data-testid="includedNumberedOnly">{{ StoreWords::INCLUDED_NUMBERED_ONLY }}</div>
                </fieldset>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
