{{--
    The item page's fieldset "Included with" (SVC-11): one row (admin.store.includedRow) for each row of units
    a plan, a role or a certification includes, as readItem gives them, and "+ Add plan, role or certification"
    (<x-repeater>). $included holds the records to choose from by type, with a list's refusal, drawn in the
    fieldset with its type disabled, or that the person may not list the type; where they may list none, Add is
    drawn disabled with the sentence that says why. The field ItemInput::INCLUDED_DRAWN says the form drew the
    rows, so a save with every row removed sends none. For a new item it is enabled only while it has numbered
    units, and says so while disabled (<x-fits>).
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
