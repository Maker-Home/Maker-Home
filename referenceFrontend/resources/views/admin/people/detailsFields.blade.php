{{--
    A person's contact details as form fields, named as the people operations name them, for the form
    $form: the email messages go to, the phone, the postal address and the emergency contact. $person is
    the record they start from, or null for a new person. With $imported true the email address and the
    phone, which the import source is in charge of, are left out, so the form does not send them (MIG-25).
--}}
@php
    $address = $person?->postalAddress;
    $contact = $person?->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
@endphp
@if (! ($imported ?? false))
@include('admin.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email for messages', 'type' => 'email', 'autocomplete' => 'off', 'value' => $person?->email ?? ''])
@include('admin.shared.field', ['field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $person?->phone ?? ''])
@endif
<fieldset class="mb-3">
    <legend class="form-label">Postal address</legend>
    @for ($line = 0; $line < \App\Http\Controllers\Admin\People\PersonInput::ADDRESS_LINES; $line++)
        @include('admin.shared.field', ['field' => 'postalAddress.lines.'.$line, 'name' => 'postalAddress[lines]['.$line.']', 'label' => 'Line '.($line + 1), 'autocomplete' => 'off', 'value' => $address->lines[$line] ?? ''])
    @endfor
    @include('admin.shared.field', ['field' => 'postalAddress.city', 'name' => 'postalAddress[city]', 'label' => 'City', 'autocomplete' => 'off', 'value' => $address?->city ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.region', 'name' => 'postalAddress[region]', 'label' => 'Region', 'autocomplete' => 'off', 'value' => $address?->region ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.postalCode', 'name' => 'postalAddress[postalCode]', 'label' => 'Postal code', 'autocomplete' => 'off', 'value' => $address?->postalCode ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.country', 'name' => 'postalAddress[country]', 'label' => 'Country', 'autocomplete' => 'off', 'hint' => 'Its two-letter code.', 'value' => $address?->country ?? ''])
</fieldset>
<fieldset class="mb-3">
    <legend class="form-label">Emergency contact</legend>
    @include('admin.shared.field', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Their name', 'autocomplete' => 'off', 'value' => $contact?->name ?? ''])
    @include('admin.shared.field', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Their phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $contact?->phone ?? ''])
    @include('admin.shared.field', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => 'What they are to the person', 'autocomplete' => 'off', 'value' => $relationship])
</fieldset>
