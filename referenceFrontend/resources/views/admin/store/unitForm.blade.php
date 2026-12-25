{{--
    The form that adds a unit to an item (SVC-1), a form's own page: $itemId is the item's id and $itemName its
    name. It asks the unit's number and where it is, and carries $idempotencyKey, so a second press adds one unit.
--}}
@use('App\Http\Controllers\Admin\Store\SaveUnit')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveUnit::FORM;
    $title = 'Add a unit to '.$itemName;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="addItemUnit" :title="$title" id="unit" testid="unitForm" save="Add the unit" method="post"
                  :back="route('admin.store.show', ['itemId' => $itemId])"
                  :action="route('admin.store.units.add', ['itemId' => $itemId])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, null)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="number" label="Number" width="short" required hint="As it is labeled, such as 14 or B-3. Letters and digits, with spaces, dots and dashes inside it." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="location" label="Location" width="medium" required hint="As a person finds it, such as Rack B, top shelf." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
