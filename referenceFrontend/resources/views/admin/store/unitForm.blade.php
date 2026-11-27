{{--
    The form that adds a unit to a item or changes one (App\Http\Controllers\Admin\Store\ShowUnitForm,
    SVC-1): $itemId is the item's id, $itemName its name for a new unit, and $unit the unit changed,
    or null for a new one, with $etag, the unit's version tag as its read gave it, which a change sends
    back (App\Support\Admin\RecordTags); null for a new one. It asks the unit's number and where it is. It is a form's own page
    (<x-modal-page>): the units page opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Store\SaveUnit')
@php
    $form = SaveUnit::FORM;
    $title = $unit === null ? 'Add a unit to '.$itemName : 'Edit unit '.$unit->number;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="unit" testid="unitForm" :save="$unit === null ? 'Add the unit' : 'Save the changes'" :method="$unit === null ? 'post' : 'patch'"
                  :back="route('admin.store.show', ['itemId' => $itemId])"
                  :action="$unit === null ? route('admin.store.units.add', ['itemId' => $itemId]) : route('admin.store.unit.change', ['itemUnitId' => $unit->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $etag)">
        <x-field :form="$form" :faults="$faults" field="number" label="Number" :value="$unit?->number" required hint="As it is labeled, such as 14 or B-3. Letters and digits, with spaces, dots and dashes inside it." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="location" label="Location" :value="$unit?->location" required hint="As a person finds it, such as Rack B, top shelf." autocomplete="off" />
    </x-modal-page>
</x-layouts.admin>
