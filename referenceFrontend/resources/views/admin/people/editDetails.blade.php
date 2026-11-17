{{--
    Edit details (App\Http\Controllers\Admin\People\ShowEditDetails, ADM-2, MEM-13): the person's name and
    date of birth where $mayCorrectName and $mayCorrectBirth, and their contact details and emergency
    contact where $mayChangeContact. A field the import source is in charge of is drawn disabled and marked
    Imported. The form carries the values it was drawn with, so a save sends only what was typed otherwise.
    It is a form's own page (<x-modal-page>): the Details card opens it in a modal, and it is a page of its
    own with script off. A refusal comes back here with the server's words, what was typed, and what was
    saved before it.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Admin\People\ShowEditDetails')
@php
    $imported = $person->inChargeElsewhere === true;
@endphp
<x-layouts.admin :title="ShowEditDetails::TITLE" width="reading">
    <x-modal-page :title="ShowEditDetails::TITLE" id="details" testid="detailsForm" save="Save"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.details', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor('details')">
        <x-slot:line>{{ $person->name }}</x-slot:line>
        @if ($faults->done !== null && $faults->refusalFor('details') !== null)
            <div class="alert alert-success" role="status" data-testid="savedBefore">{{ $faults->done }}</div>
        @endif
        @if ($mayCorrectName)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[name]" value="{{ $person->name }}">
            @endif
            @include('admin.shared.field', ['form' => 'details', 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => ! $imported, 'autocomplete' => 'off', 'value' => $person->name, 'disabled' => $imported, 'hint' => $imported ? 'Imported' : null])
        @endif
        @if ($mayCorrectBirth)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[dateOfBirth]" value="{{ $person->dateOfBirth ?? '' }}">
            @endif
            @include('admin.shared.field', ['form' => 'details', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'value' => $person->dateOfBirth ?? '', 'disabled' => $imported, 'hint' => $imported ? 'Imported' : null])
        @endif
        @if ($mayChangeContact)
            @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => true])
        @endif
    </x-modal-page>
</x-layouts.admin>
