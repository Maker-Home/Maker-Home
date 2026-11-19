{{--
    Assigning a person an item (App\Http\Controllers\Admin\Store\ShowAssignItem, SVC-2): $person is the
    person it is for, and $items the items on offer that are no donation the API gave, with $itemsRefusal where it refused.
    Each recurring price of each item is a choice, the term's id its value; an item with no free unit is said so and
    offers none. Then whether its first term is given without charge, with the reason, or charged to the saved
    card of the person who pays for them. $idempotencyKey is the key the form sends, so a second press gives no
    second holding. It is a form's own page (<x-modal-page>): the person's page opens it in a modal, and it is
    a page of its own with script off.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\Http\Controllers\Admin\Store\AssignItem')
@use('App\Http\Controllers\Admin\Store\ShowAssignItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\StoreWords')
@php
    $form = AssignItem::FORM;
    $typed = $faults->form === $form;
    $chosen = $typed ? old('itemPriceId') : null;
    $free = $typed && old('withoutCharge') === '1';
@endphp
<x-layouts.admin :title="ShowAssignItem::TITLE" width="reading">
    <x-modal-page :title="ShowAssignItem::TITLE" id="assignItem" testid="assignItemForm" save="Assign it"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.items.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}</x-slot:line>
        @if ($itemsRefusal !== null)
            <x-refusal :refusal="$itemsRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <fieldset class="mb-3">
            <legend class="form-label required">Item</legend>
            @forelse ($items as $item)
                <div class="mb-2" data-testid="assignChoice">
                    <div class="fw-bold">{{ $item->name }}</div>
                    @if (ItemWords::noneFree($item))
                        <div class="text-secondary small" data-testid="noneFree">{{ StoreWords::NONE_FREE }}</div>
                    @else
                        @foreach ($item->prices as $term)
                            @if ($term->offered && $term->term !== ItemPriceTerm::Once)
                                <label class="form-check">
                                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'itemPriceId') !== null]) type="radio" name="itemPriceId" value="{{ $term->id }}" required @checked($chosen === $term->id)>
                                    <span class="form-check-label">{{ StoreWords::price($term) }}</span>
                                </label>
                            @endif
                        @endforeach
                    @endif
                </div>
            @empty
                <p class="text-secondary mb-0" data-testid="noItemsToGive">No items are offered.</p>
            @endforelse
            @if ($faults->fieldFor($form, 'itemPriceId') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'itemPriceId') }}</div>
            @endif
        </fieldset>
        <div class="mb-3">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="withoutCharge" value="1" @checked($free) aria-describedby="assignFreeHint">
                <span class="form-check-label">Give the first payment without charge</span>
            </label>
            <div class="form-hint" id="assignFreeHint">Left off, the first payment is charged now to the saved card of whoever pays for them. Later payments are charged as usual.</div>
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason for assigning it without charge', 'type' => 'textarea', 'hint' => 'Only when it is given without charge. Only admins read it.'])
    </x-modal-page>
</x-layouts.admin>
