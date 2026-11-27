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
    $donation = $item?->donation ?? ($typed && old('donation') === '1');
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $setWhenMade = $form.'-setWhenMade';
    $chosenDonation = $item?->donation ?? $donation;
    $chosenNumbered = $item?->numbered ?? $numbered;
    $terms = ItemPriceTerm::cases();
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
            <div class="mb-3" data-testid="donationField">
                <x-choices name="donation" :id="$form.'-donation'" label="This is a donation" :choices="$yesNo" :value="$chosenDonation ? '1' : '0'" :disabled="$item !== null"
                           :hint="StoreWords::DONATION_HINT" :form="$form" field="donation" :faults="$faults" :aria-describedby="$item === null ? null : $setWhenMade.'-donation'" />
                @if ($item !== null)
                    <div class="form-hint" id="{{ $setWhenMade }}-donation" data-testid="donationSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                @endif
            </div>
            <x-choices class="mb-3" name="takenBy" :id="$form.'-takenBy'" label="Who can buy it" required stacked :hide-label="false" :value="$takenBy" :form="$form" field="takenBy" :faults="$faults"
                       :choices="collect(ItemTakenBy::cases())->mapWithKeys(static fn (ItemTakenBy $case): array => [$case->value => StoreWords::buyerChoice($case)])->all()" />
            <fieldset class="mb-3" @if ($item === null) data-mh-enabled-when="donation:0" @endif data-testid="numberedField" @disabled($item !== null)>
                <x-choices name="numbered" :id="$form.'-numbered'" label="Numbered units" :choices="$yesNo" :value="$chosenNumbered ? '1' : '0'"
                           :hint="StoreWords::NUMBERED_HINT" :form="$form" field="numbered" :faults="$faults" :aria-describedby="$item === null ? $form.'-numberedDonation' : $setWhenMade.'-numbered'" />
                @if ($item === null)
                    <div class="form-hint" id="{{ $form }}-numberedDonation" data-mh-disabled-words hidden data-testid="numberedDonation">{{ StoreWords::NO_UNITS_FOR_DONATION }}</div>
                @else
                    <div class="form-hint" id="{{ $setWhenMade }}-numbered" data-testid="numberedSetWhenMade">{{ StoreWords::SET_WHEN_MADE }}</div>
                @endif
            </fieldset>
            <x-field :form="$form" :faults="$faults" field="gracePeriodDays" label="Grace period, in days" type="number" :value="$graceDays" required :hint="StoreWords::GRACE_HINT" api-field="gracePeriodSeconds" />
            @if ($classesRefusal !== null)
                <x-refusal :refusal="$classesRefusal" />
            @elseif ($classes !== null)
                <fieldset @if ($item === null) data-mh-enabled-when="donation:0" @endif @disabled($item?->donation === true) data-testid="taxClassField">
                    <x-field :form="$form" :faults="$faults" :field="SaveItem::TAX_CLASS" label="Tax class" type="select" :value="$item?->taxClassKey ?? ''" testid="taxClass" :no-permission="! $mayTax"
                             :options="($classes !== [] || ($item?->taxClassKey ?? '') === '' ? ['' => 'Default'] : []) + collect($classes)->mapWithKeys(static fn ($class): array => [$class->key => $class->name.($class->taxed ? '' : ' (not taxed)')])->all()" />
                    <x-field :form="$form" :faults="$faults" :field="SaveItem::ADVISED_BY" :name="SaveItem::ADVISED_BY" label="Who advised this tax class" value="" autocomplete="off" :no-permission="! $mayTax" />
                    @if ($item === null || $item->donation)
                        <div class="form-hint mb-3" data-mh-disabled-words @if ($item === null) hidden @endif data-testid="taxClassDonation">{{ StoreWords::DONATION_TAX }}</div>
                    @endif
                </fieldset>
            @endif
            <div class="mb-3">
                <x-field :form="$form" :faults="$faults" field="offered" label="Offered in the Store" type="checkbox" :checked="$item?->offered ?? true" :hint="StoreWords::OFFERED_HINT" />
            </div>
            <div class="mb-3" data-testid="shownInStoreField">
                <x-field :form="$form" :faults="$faults" :field="ItemInput::SHOWN_IN_STORE" label="Shown in the Store" type="checkbox" :checked="$item?->shownInStore ?? true" :hint="StoreWords::SHOWN_IN_STORE_HINT" />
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
