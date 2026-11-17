{{--
    The form that adds a service or changes one (App\Http\Controllers\Admin\Items\ShowItemForm, SVC-1,
    SVC-3). $item is the service changed, or null for a new one. It asks the name, a price by the month and
    by the year, either left empty for a term it is not offered on, the currency, who may take it, the grace in
    days and whether it may be taken now; a new one also asks whether it hands out numbered units, which never
    changes. Each field is named as App\Http\Controllers\Admin\Items\ItemInput reads it. It is a form's
    own page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\PlanTerm')
@use('App\ApiClient\ItemTakenBy')
@use('App\Http\Controllers\Admin\Items\SaveItem')
@use('App\Http\Controllers\Admin\Items\ItemInput')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\ItemWords')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = SaveItem::FORM;
    $title = $item === null ? 'New item' : 'Edit '.$item->name;
    $typed = $faults->form === $form;
    $prices = [];
    $currency = '';
    foreach ($item?->prices ?? [] as $term) {
        if ($term->offered && $term->price !== null) {
            $prices[$term->term instanceof \BackedEnum ? $term->term->value : $term->term] = MoneyAmount::typed($term->price->amount, $term->price->currency);
            $currency = $term->price->currency;
        }
    }
    // The currency is the organization's, set once in Settings: an item's own stands where it has prices already.
    $currency = $currency !== '' ? $currency : ($organization->organization()?->currency ?? '');
    $takenBy = $item === null ? ItemTakenBy::MembersInGoodStanding->value : ($item->takenBy instanceof \BackedEnum ? $item->takenBy->value : $item->takenBy);
    $takenBy = $typed ? old('takenBy', $takenBy) : $takenBy;
    $offered = $typed ? old('offered') === '1' : ($item?->offered ?? true);
    $numbered = $typed && old('numbered') === '1';
    $graceDays = $item === null ? '0' : (string) intdiv($item->gracePeriodSeconds, ItemInput::DAY);
    $priceLabels = [PlanTerm::Monthly->value => 'Price by the month', PlanTerm::Yearly->value => 'Price by the year'];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="service" testid="itemForm" :save="$item === null ? 'Add the item' : 'Save the changes'" :method="$item === null ? 'post' : 'patch'"
                  :back="route('admin.items.index')" :action="$item === null ? route('admin.items.add') : route('admin.items.change', ['itemId' => $item->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $item === null ? 'Members see its name and its prices before they buy it.' : 'Whether it hands out numbered units never changes.' }}</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $item?->name, 'hint' => 'As members read it, such as Storage tote.'])
        <div class="row g-3">
            @foreach ($priceLabels as $term => $label)
                <div class="col-12 col-md-6">
                    @include('admin.shared.field', ['form' => $form, 'field' => ItemInput::PRICE.'.'.$term, 'apiField' => $term === PlanTerm::Monthly->value && $faults->fieldFor($form, 'prices') !== null ? 'prices' : null, 'name' => ItemInput::PRICE.'['.$term.']', 'label' => $label, 'autocomplete' => 'off', 'value' => $prices[$term] ?? '', 'hint' => 'Such as 5.00. Leave it empty where it is not offered that way.'])
                </div>
            @endforeach
        </div>
        @if ($currency !== '')
            <input type="hidden" name="currency" value="{{ $currency }}">
        @else
            @include('admin.shared.field', ['form' => $form, 'field' => 'currency', 'name' => 'currency', 'label' => 'Currency', 'required' => true, 'autocomplete' => 'off', 'value' => $currency, 'hint' => 'Three letters, such as USD.'])
        @endif
        <fieldset class="mb-3">
            <legend class="form-label required">Who can buy it</legend>
            @foreach (ItemTakenBy::cases() as $case)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'takenBy') !== null]) type="radio" name="takenBy" value="{{ $case->value }}" required @checked($takenBy === $case->value)>
                    <span class="form-check-label">{{ ItemWords::takenBy($case) }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'takenBy') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'takenBy') }}</div>
            @endif
        </fieldset>
        @include('admin.shared.field', ['form' => $form, 'field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'value' => $graceDays, 'hint' => 'How many days a holding still runs after a missed payment.'])
        @if ($item === null)
            <div class="mb-3">
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="numbered" value="1" @checked($numbered) aria-describedby="itemNumberedHint">
                    <span class="form-check-label">It hands out numbered units</span>
                </label>
                <div class="form-hint" id="itemNumberedHint">Such as totes or pallet spaces, each with its own number and place. Then it is limited to the units you add. This never changes.</div>
            </div>
        @endif
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="offered" value="1" @checked($offered)>
            <span class="form-check-label">Offered in the Store</span>
        </label>
    </x-modal-page>
</x-layouts.admin>
