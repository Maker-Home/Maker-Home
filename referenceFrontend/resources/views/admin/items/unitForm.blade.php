{{--
    The form that adds a unit to a service or changes one (App\Http\Controllers\Admin\Items\ShowUnitForm,
    SVC-1): $itemId is the service's id, $itemName its name for a new unit, and $unit the unit changed,
    or null for a new one. It asks the unit's number and where it is. It is a form's own page
    (<x-modal-page>): the units page opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Items\SaveUnit')
@php
    $form = SaveUnit::FORM;
    $title = $unit === null ? 'Add a unit to '.$itemName : 'Edit unit '.$unit->number;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="unit" testid="unitForm" :save="$unit === null ? 'Add the unit' : 'Save the changes'" :method="$unit === null ? 'post' : 'patch'"
                  :back="route('admin.items.units', ['itemId' => $itemId])"
                  :action="$unit === null ? route('admin.items.units.add', ['itemId' => $itemId]) : route('admin.items.unit.change', ['itemUnitId' => $unit->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $unit === null ? 'It is free once it is added.' : 'Who has it does not change.' }}</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'number', 'name' => 'number', 'label' => 'Number', 'required' => true, 'autocomplete' => 'off', 'value' => $unit?->number, 'hint' => 'As it is labeled, such as 14 or B-3. Letters and digits, with spaces, dots and dashes inside it.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'location', 'name' => 'location', 'label' => 'Location', 'required' => true, 'autocomplete' => 'off', 'value' => $unit?->location, 'hint' => 'As a person finds it, such as Rack B, top shelf.'])
    </x-modal-page>
</x-layouts.admin>
