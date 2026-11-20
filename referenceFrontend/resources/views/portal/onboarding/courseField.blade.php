{{--
    Edit, on the step of a field a course lists (App\Http\Controllers\Portal\Onboarding\ShowCourseField,
    MEM-22, MEM-13), a form's own page (<x-modal-page>) that the person's page opens in the modal, made for
    a phone. $title is the field's name and $type which field it is: the date of birth, a date; the
    emergency contact, its name, phone and relationship; or one of the organization's fields, its text,
    of at most $maxLength characters. Each starts from the value on record ($person, $value), and an
    emptied one removes it. It sends $field, the field's token, to $action; $back is the person's page. A
    refusal comes back here in the server's words, on its field where it names one.
    It carries $etag, the version tag of the person it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\ApiClient\InstructorEditableField')
@use('App\Http\Controllers\Portal\Onboarding\SetCourseField')
@php
    $form = SetCourseField::EDIT_FORM;
    $contact = $person->emergencyContact;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="courseField" testid="courseFieldForm" save="Save" method="patch"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag">
        <input type="hidden" name="{{ SetCourseField::FIELD }}" value="{{ $field }}">
        @if ($type === InstructorEditableField::DateOfBirth)
            @include('admin.shared.field', ['field' => 'dateOfBirth', 'name' => 'dateOfBirth', 'label' => 'Date of birth', 'type' => 'date', 'autocomplete' => 'off', 'value' => $person->dateOfBirth ?? ''])
        @elseif ($type === InstructorEditableField::EmergencyContact)
            @include('admin.shared.field', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Name', 'autocomplete' => 'off', 'value' => $contact?->name ?? ''])
            @include('admin.shared.field', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $contact?->phone ?? ''])
            @include('admin.shared.field', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => 'Relationship', 'autocomplete' => 'off', 'value' => $contact?->relationship ?? ''])
        @else
            @include('admin.shared.field', ['field' => SetCourseField::VALUE, 'apiField' => 'profileFields.0.value', 'name' => SetCourseField::VALUE, 'label' => $title, 'autocomplete' => 'off', 'maxlength' => $maxLength, 'value' => $value])
        @endif
    </x-modal-page>
</x-layouts.portal>
