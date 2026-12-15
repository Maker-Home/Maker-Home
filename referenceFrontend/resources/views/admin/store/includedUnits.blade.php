{{--
    The item page's fieldset "Included with" (admin.store.show, SVC-11): the units of an item with numbered
    units that a plan, a role or a certification includes without charge. A table with one row for each row
    the item has, as readItem gives them, none where it has none, under the headings Type, Plan, role or
    certification, and Units, with Remove on each and "+ Add plan, role or certification" under them
    (<x-repeater>, admin.store.includedRow, which says what a row holds). The
    records to choose from are as $included holds them (App\Http\Controllers\Admin\Store\ItemFormChoices:
    listPlans, listRoles, listCertifications); a list the API refused is drawn disabled, with its refusal
    in the fieldset; where the person may list no type, "+ Add" is drawn disabled with the sentence that
    says why (IncludedWords::cannotSee). Saving sends every row whole
    (App\Http\Controllers\Admin\Store\ItemInput): the field ItemInput::INCLUDED_DRAWN says the form drew
    the rows, so a save with every row removed sends none. For a new item it is enabled only while it has
    numbered units, and says so while it is disabled (<x-fits>). What the server or the form refused of the
    rows is drawn in the fieldset, in its words.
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
<x-fits as="fieldset" class="mb-3" data-testid="includedField" :enabled-when="$item === null ? 'numbered:1' : null" :current="$chosenNumbered ? '1' : '0'">
    <legend class="form-label">Included with</legend>
    @if ($item === null)
        <x-fits.words class="form-hint mb-2" data-testid="includedNumberedOnly">{{ \App\Support\Admin\StoreWords::INCLUDED_NUMBERED_ONLY }}</x-fits.words>
    @endif
    <input type="hidden" name="{{ ItemInput::INCLUDED_DRAWN }}" value="1">
    @foreach ($includedFaults as $words)
        <div class="invalid-feedback d-block mb-2" data-testid="includedFault">{{ $words }}</div>
    @endforeach
    @foreach (IncludedUnitType::cases() as $type)
        @if ($included[$type->value]['refusal'] !== null)
            <x-refusal :refusal="$included[$type->value]['refusal']" />
        @endif
    @endforeach
    @if ($listable === [])
        <div class="form-hint" id="{{ $form }}-includedDenied" data-testid="includedDenied">{{ implode(' ', $deniedWords) }}</div>
    @endif
    <x-repeater :name="ItemInput::INCLUDED" thing="plan, role or certification" :rows="$includedRows" :blank="ItemInput::includedBlank($listable)" row="admin.store.includedRow"
                :columns="['Type' => 'text', 'Plan, role or certification' => 'text', 'Units' => 'count']"
                :with="['form' => $form, 'included' => $included, 'listable' => $listable, 'deniedWords' => $deniedWords]" :disabled="$listable === [] ? $form.'-includedDenied' : null" />
</x-fits>
