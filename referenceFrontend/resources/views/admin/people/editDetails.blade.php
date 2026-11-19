{{--
    Edit details (App\Http\Controllers\Admin\People\ShowEditDetails, ADM-2, MEM-13): the person's legal name
    where the read gave it, drawn disabled with the kit's sentence without $mayCorrectName; their display
    name, drawn disabled so without $mayChangeName; their date of birth where $birthShown, drawn disabled so
    without $mayCorrectBirth; and their contact details and emergency contact where the read gave them,
    drawn disabled so without $mayChangeContact, when the form does not carry their drawn values either. A field the import source is in charge
    of is drawn disabled and marked Imported: the legal name, never the display name, which the import
    does not bring. The form carries the values it was drawn with, so a save sends only what was typed otherwise.
    It is a form's own page (<x-modal-page>): the Details card opens it in a modal, and it is a page of its
    own with script off. A refusal comes back here with the server's words, what was typed, and what was
    saved before it.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Admin\People\ShowEditDetails')
@use('App\Support\PersonNames')
@php
    $imported = $person->inChargeElsewhere === true;
@endphp
<x-layouts.admin :title="ShowEditDetails::TITLE" width="reading">
    <x-modal-page :title="ShowEditDetails::TITLE" id="details" testid="detailsForm" save="Save"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.details', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor('details')">
        <x-slot:line>{{ $person->displayName }}</x-slot:line>
        @if ($faults->done !== null && $faults->refusalFor('details') !== null)
            <div class="alert alert-success" role="status" data-testid="savedBefore">{{ $faults->done }}</div>
        @endif
        @if ($person->legalName !== null)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName }}">
            @endif
            @include('admin.shared.field', ['form' => 'details', 'field' => 'legalName', 'name' => 'legalName', 'testid' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'required' => $mayCorrectName && ! $imported, 'autocomplete' => 'name', 'maxlength' => PersonNames::MAX_LENGTH, 'value' => $person->legalName, 'disabled' => $imported, 'noPermission' => ! $mayCorrectName, 'hint' => $imported ? 'Imported' : PersonNames::LEGAL_HINT])
        @endif
        <input type="hidden" name="{{ PersonInput::DRAWN }}[displayName]" value="{{ $person->displayName }}">
        @include('admin.shared.field', ['form' => 'details', 'field' => 'displayName', 'name' => 'displayName', 'testid' => 'displayName', 'label' => PersonNames::DISPLAY_LABEL, 'required' => $mayChangeName, 'autocomplete' => 'off', 'maxlength' => PersonNames::MAX_LENGTH, 'value' => $person->displayName, 'noPermission' => ! $mayChangeName, 'hint' => PersonNames::DISPLAY_HINT_CHANGE])
        @if ($birthShown)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[dateOfBirth]" value="{{ $person->dateOfBirth ?? '' }}">
            @endif
            @include('admin.shared.field', ['form' => 'details', 'field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'value' => $person->dateOfBirth ?? '', 'disabled' => $imported, 'noPermission' => ! $mayCorrectBirth, 'hint' => $imported ? 'Imported' : null])
        @endif
        @if ($person->contactPoints !== null)
            @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => $mayChangeContact, 'noPermission' => ! $mayChangeContact])
        @endif
    </x-modal-page>
</x-layouts.admin>
