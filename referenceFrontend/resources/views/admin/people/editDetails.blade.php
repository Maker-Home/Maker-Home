{{--
    Edit details (App\Http\Controllers\Admin\People\ShowEditDetails, ADM-2, MEM-13): the person's legal name
    where the read gave it, drawn disabled with the kit's sentence without $mayCorrectName; their display
    name, drawn disabled so without $mayChangeName; their date of birth where $birthShown, drawn disabled so
    without $mayCorrectBirth; and their contact details and emergency contact where the read gave them,
    drawn disabled so without $mayChangeContact, when the form does not carry their drawn values either. A field the import source is in charge
    of is drawn disabled and marked Imported: the legal name, never the display name, which the import
    does not bring. Where an ID check accepted the legal name ($person->legalNameLocked), its hint says
    so, with the check's day where the read gave it ($acceptedOn), and Reason is asked under it, sent with
    a changed legal name; on the caller's own record ($ownRecord) the locked name, the date of birth and the private photo are drawn disabled, since the server lets another admin alone change them. The form carries the values it was drawn with, so a save sends only what was typed otherwise.
    After them, one input for each field the organization defines that the read gave the caller
    ($ownFields, from App\Http\Controllers\Admin\People\ShowEditDetails, or the refusal of their read
    drawn in their place), by the field's type (admin.shared.profileFieldInput), labelled with its name
    and starting from the value on record, drawn disabled
    so without $mayChangeContact (and then not sent), the form carrying the values they were drawn with.
    Last, the groups Photo and Private photo (admin.people.photoFields), sent as files: a refusal of a file
    alone is drawn beside its field and not above the form.
    It is a form's own page (<x-modal-page>): the Details card opens it in a modal, and it is a page of its
    own with script off. It carries $etag, the version tag of the person it was drawn with
    (App\Support\Admin\RecordTags). A refusal comes back here with the server's words; $othersSaved says a
    later call of the save was refused after an earlier one saved (App\Support\Admin\SeveralCallSave): the
    line it holds, that the other changes were saved or that some were and the rest is to be sent again,
    stands above the fields.
--}}
@use('App\Http\Controllers\Admin\People\PersonInput')
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
@use('App\Http\Controllers\Admin\People\ShowEditDetails')
@use('App\Support\PersonNames')
@php
    $imported = $person->inChargeElsewhere === true;
    $locked = $person->legalNameLocked === true;
    $ownLocked = $locked && $ownRecord;
    $legalHint = match (true) {
        $imported => 'Imported',
        $ownLocked => "You can't change your own legal name after your ID check. Another admin can.",
        $locked => $acceptedOn !== null ? 'Accepted by an ID check on '.$acceptedOn.'.' : 'Accepted by an ID check.',
        default => PersonNames::LEGAL_HINT,
    };
    $refusal = $faults->refusalFor('details');
    $fileOnly = $refusal !== null && in_array($refusal->message, array_intersect_key($refusal->fields, [PersonPhotoInput::PHOTO_FIELD => true, PersonPhotoInput::PRIVATE_PHOTO_FIELD => true]), true);
@endphp
<x-layouts.admin :title="ShowEditDetails::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowEditDetails::TITLE" id="details" testid="detailsForm" save="Save" files
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.details', ['personId' => $person->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])"
                  :refusal="$fileOnly ? null : $refusal" :etag="$etag">
        <x-slot:line>{{ $person->displayName }}</x-slot:line>
        @if ($othersSaved)
            <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
        @endif
        @if ($person->legalName !== null)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[legalName]" value="{{ $person->legalName }}">
            @endif
            <x-field form="details" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" :value="$person->legalName" :required="$mayCorrectName && ! $imported && ! $ownLocked" :hint="$legalHint" testid="legalName" autocomplete="name" :maxlength="PersonNames::MAX_LENGTH" :disabled="$imported || $ownLocked" :no-permission="! $mayCorrectName" />
            @if ($locked && ! $imported && ! $ownLocked)
                <x-field form="details" :faults="$faults" field="reason" label="Reason" value="" hint="Say why the legal name changes." testid="reason" autocomplete="off" :maxlength="PersonNames::REASON_MAX_LENGTH" :no-permission="! $mayCorrectName" />
            @endif
        @endif
        <input type="hidden" name="{{ PersonInput::DRAWN }}[displayName]" value="{{ $person->displayName }}">
        <x-field form="details" :faults="$faults" field="displayName" :label="PersonNames::DISPLAY_LABEL" :value="$person->displayName" :required="$mayChangeName" :hint="PersonNames::DISPLAY_HINT_CHANGE" testid="displayName" autocomplete="off" :maxlength="PersonNames::MAX_LENGTH" :no-permission="! $mayChangeName" />
        @if ($birthShown)
            @if (! $imported)
                <input type="hidden" name="{{ PersonInput::DRAWN }}[dateOfBirth]" value="{{ $person->dateOfBirth ?? '' }}">
            @endif
            <x-field form="details" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" :value="$person->dateOfBirth ?? ''" :hint="$imported ? 'Imported' : ($ownRecord ? 'You can\'t change your own date of birth. Another admin can.' : null)" autocomplete="off" :disabled="$imported || $ownRecord" :no-permission="! $mayCorrectBirth" />
        @endif
        @if ($person->contactPoints !== null)
            @include('admin.people.detailsFields', ['form' => 'details', 'imported' => $imported, 'drawn' => $mayChangeContact, 'noPermission' => ! $mayChangeContact])
        @endif
        @if ($ownFields instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$ownFields" />
        @elseif ($ownFields !== [])
            <p class="form-hint mb-3" data-testid="ownFieldsHint">Leave a field empty to clear it.</p>
            @foreach ($ownFields as $own)
                @foreach (\App\Support\Admin\ProfileFieldInput::hidden(PersonInput::DRAWN.'['.PersonInput::PROFILE_FIELDS.']['.$own['field']->key.']', \App\Support\Admin\ProfileFieldInput::typeOf($own['field']->type), $own['value']) as $drawnName => $drawnValue)
                    <input type="hidden" name="{{ $drawnName }}" value="{{ $drawnValue }}">
                @endforeach
                @include('admin.shared.profileFieldInput', ['form' => 'details', 'field' => PersonInput::PROFILE_FIELDS.'.'.$own['field']->key, 'name' => PersonInput::PROFILE_FIELDS.'['.$own['field']->key.']', 'definition' => $own['field'], 'value' => $own['value'], 'noPermission' => ! $mayChangeContact])
            @endforeach
        @endif
        @include('admin.people.photoFields')
    </x-modal-page>
</x-layouts.admin>
