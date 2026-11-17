{{--
    The fields of a person's contact details and emergency contact, named as changePerson names
    them (App\Http\Controllers\Portal\Profile\DetailsInput), for the form $form. $person is the record
    they start from; $own is false for a child's details, kept by their guardian. What was typed comes
    back after a refusal of this form (portal.shared.field). The form around them is the page's
    <x-modal-page> (portal.profile.edit).
--}}
@php
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
@endphp
@include('portal.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email for messages', 'type' => 'email', 'autocomplete' => 'email', 'hint' => $own ? 'We send messages here. Your sign-in email is set under Sign-in and security.' : 'Messages to them go here.', 'value' => $person->email ?? ''])
@include('portal.shared.field', ['field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'tel', 'value' => $person->phone ?? ''])
<fieldset class="mb-3">
    <legend class="form-label">Postal address</legend>
    @for ($line = 0; $line < \App\Http\Controllers\Portal\Profile\DetailsInput::ADDRESS_LINES; $line++)
        @include('portal.shared.field', ['field' => 'postalAddress.lines.'.$line, 'name' => 'postalAddress[lines]['.$line.']', 'label' => 'Address line '.($line + 1), 'value' => $address->lines[$line] ?? ''])
    @endfor
    @include('portal.shared.field', ['field' => 'postalAddress.city', 'name' => 'postalAddress[city]', 'label' => 'City', 'value' => $address?->city ?? ''])
    @include('portal.shared.field', ['field' => 'postalAddress.region', 'name' => 'postalAddress[region]', 'label' => 'Region', 'value' => $address?->region ?? ''])
    @include('portal.shared.field', ['field' => 'postalAddress.postalCode', 'name' => 'postalAddress[postalCode]', 'label' => 'Postal code', 'value' => $address?->postalCode ?? ''])
    @include('portal.shared.field', ['field' => 'postalAddress.country', 'name' => 'postalAddress[country]', 'label' => 'Country', 'hint' => 'The two-letter code, such as US.', 'value' => $address?->country ?? ''])
</fieldset>
<fieldset class="mb-0">
    <legend class="form-label">Emergency contact</legend>
    @include('portal.shared.field', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Their name', 'value' => $contact?->name ?? ''])
    @include('portal.shared.field', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Their phone', 'type' => 'tel', 'value' => $contact?->phone ?? ''])
    @include('portal.shared.field', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => $own ? 'Their relationship to you' : 'Their relationship to your child', 'value' => $relationship])
</fieldset>
