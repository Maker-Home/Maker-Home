{{--
    Edit, on the step of a field a program lists (App\Http\Controllers\Portal\Onboarding\ShowProgramField,
    MEM-22, MEM-13), a form's own page (<x-modal-page>) that the person's page opens in the modal, made for
    a phone. $title is the field's name and $type which field it is: the date of birth, a date; the
    emergency contact, its name, phone and relationship; or one of the organization's fields
    ($definition), drawn by its type (admin.shared.profileFieldInput). Each starts from the value on record ($person, $value, typed as the API answered it), and an
    emptied one removes it. It sends $field, the field's token, to $action; $back is the person's page. A
    refusal comes back here in the server's words, on its field where it names one.
    It carries $etag, the version tag of the person it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\ApiClient\InstructorEditableField')
@use('App\Http\Controllers\Portal\Onboarding\SetProgramField')
@php
    $form = SetProgramField::EDIT_FORM;
    $contact = $person->emergencyContact;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="programField" testid="programFieldForm" save="Save" method="patch"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag">
        <input type="hidden" name="{{ SetProgramField::FIELD }}" value="{{ $field }}">
        @if ($type === InstructorEditableField::DateOfBirth)
            <x-field :form="$form" :faults="$faults" field="dateOfBirth" label="Date of birth" type="date" width="short" :value="$person->dateOfBirth ?? ''" autocomplete="off" />
        @elseif ($type === InstructorEditableField::EmergencyContact)
            <x-field-row>
                <x-field :form="$form" :faults="$faults" field="emergencyContact.name" label="Name" width="medium" :value="$contact?->name ?? ''" autocomplete="off" />
                <x-field :form="$form" :faults="$faults" field="emergencyContact.phone" label="Phone" type="tel" width="medium" :value="$contact?->phone ?? ''" autocomplete="off" />
                <x-field :form="$form" :faults="$faults" field="emergencyContact.relationship" label="Relationship" width="medium" :value="$contact?->relationship ?? ''" autocomplete="off" />
            </x-field-row>
        @else
            @include('admin.shared.profileFieldInput', ['field' => 'profileFields.0.value', 'name' => SetProgramField::VALUE, 'definition' => $definition, 'value' => $value])
        @endif
    </x-modal-page>
</x-layouts.portal>
