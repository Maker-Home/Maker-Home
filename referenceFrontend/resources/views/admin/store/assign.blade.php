{{--
    Assigning a person an item (SVC-2), a form's own page (<x-modal-page>). $person is the person it is for;
    $items the items on offer that are no donation, each recurring price a choice by its id, an item with no
    free unit said so and offering none, with $itemsRefusal where the list was refused; $idempotencyKey the
    key the form sends; $refusal the refusal drawn beside the form, the assignment's or the preview's.

    Assign sends the form back, and the page then draws the confirm in its place: $preview, what the
    assignment would charge, with $chosenPrice, the item and the price chosen, and $shown, the amount the
    payer's saved card will be charged as Confirm carries it back; the choices are carried in hidden fields,
    and Confirm is drawn disabled with the reason where no unit is free. $keyFor names the assignment the key
    was last sent for, so Assign keeps the key for the same assignment and makes a new one for another.
--}}
@use('App\ApiClient\ItemPriceTerm')
@use('App\Http\Controllers\Admin\Store\AssignItem')
@use('App\Http\Controllers\Admin\Store\ShowAssignItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\StoreWords')
@php
    $form = AssignItem::FORM;
    $typed = $faults->form === $form;
    $chosen = $typed ? old('itemPriceId') : null;
    $free = $typed && old('withoutCharge') === '1';
    $noneFree = $preview !== null && $preview->freeUnits !== null && $preview->freeUnits <= 0;
    $included = $preview !== null && $preview->includedWith !== null && ! $preview->charges && ! $free;
    $includedName = $included ? IncludedWords::name($preview->includedWith) : null;
@endphp
<x-layouts.admin :title="ShowAssignItem::TITLE" width="reading">
    @if ($preview !== null)
    <x-modal-page operation="assignItem" :title="ShowAssignItem::TITLE" id="assignItem" testid="assignItemConfirm" save="Confirm"
                  :back="route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :action="route('admin.people.items.store', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :refusal="$refusal" :save-disabled="$noneFree ? StoreWords::NONE_FREE : null">
        <x-slot:line>For {{ $person->displayName }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ ShowAssignItem::KEY_FOR }}" value="{{ $keyFor }}">
        <input type="hidden" name="itemPriceId" value="{{ $chosen }}">
        @if ($free)
            <input type="hidden" name="withoutCharge" value="1">
            <input type="hidden" name="reason" value="{{ old('reason') }}">
        @endif
        <input type="hidden" name="{{ ShowAssignItem::SHOWN }}" value="{{ $shown }}">
        @if ($chosenPrice !== null)
            <p class="fw-bold mb-2" data-testid="assignConfirmItem">{{ $chosenPrice[0]->name }}, {{ StoreWords::price($chosenPrice[1]) }}</p>
        @endif
        @if ($noneFree)
            <p class="mb-2" data-testid="assignNoneFree">{{ StoreWords::NONE_FREE }}</p>
        @endif
        <dl class="row mb-0" data-testid="assignConfirmLines">
            @if ($preview->startsOn !== null)
                <dt class="col-7">For</dt>
                <dd class="col-5 text-end" data-testid="assignDays">{{ MembershipWords::day($preview->startsOn) }} to {{ MembershipWords::day($preview->endsOn) }}</dd>
            @endif
            @if ($free)
                <dt class="col-7">Charged now</dt>
                <dd class="col-5 text-end fw-bold" data-testid="assignWithoutCharge">Given without charge</dd>
            @elseif ($included)
                <dt class="col-7">Charged now</dt>
                <dd class="col-5 text-end fw-bold" data-testid="assignIncluded">{{ $includedName === null ? 'Included. No charge.' : 'Included with '.$includedName.'. No charge.' }}</dd>
            @else
                <dt class="col-7">Price</dt>
                <dd class="col-5 text-end" data-testid="assignPrice">{{ MembershipWords::money($preview->priceBeforeTax) }}</dd>
                <dt class="col-7">Tax</dt>
                <dd class="col-5 text-end" data-testid="assignTax">{{ MembershipWords::money($preview->tax) }}</dd>
                @if ($preview->creditApplied->amount > 0)
                    <dt class="col-7">Credit</dt>
                    <dd class="col-5 text-end" data-testid="assignCredit">−{{ MembershipWords::money($preview->creditApplied) }}</dd>
                @endif
                <dt class="col-7">Charged to the saved card of whoever pays for them</dt>
                <dd class="col-5 text-end fw-bold" data-testid="assignDue">{{ MembershipWords::money($preview->amountDue) }}</dd>
            @endif
        </dl>
    </x-modal-page>
    @else
    <x-modal-page operation="assignItem" :title="ShowAssignItem::TITLE" id="assignItem" testid="assignItemForm" save="Assign it"
                  :back="route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :action="route('admin.people.items.store', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                  :refusal="$refusal">
        <x-slot:line>For {{ $person->displayName }}</x-slot:line>
        @if ($itemsRefusal !== null)
            <x-refusal :refusal="$itemsRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ ShowAssignItem::KEY_FOR }}" value="{{ $keyFor }}">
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
            <x-field :form="$form" :faults="$faults" field="withoutCharge" label="Give the first payment without charge" type="checkbox"
                     hint="Left off, the first payment is charged now to the saved card of whoever pays for them. Later payments are charged as usual." />
        </div>
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason for assigning it without charge" type="textarea" hint="Only when it is given without charge. Only admins read it." />
    </x-modal-page>
    @endif
</x-layouts.admin>
