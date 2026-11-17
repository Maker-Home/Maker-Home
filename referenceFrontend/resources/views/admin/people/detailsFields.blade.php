{{--
    A person's contact details as form fields, named as the people operations name them, for the form
    $form: the email messages go to, the phone, the postal address and the emergency contact. $person is
    the record they start from, or null for a new person. With $imported true the email address and the
    phone, which the import source is in charge of, are left out, so the form does not send them (MIG-25).
    With $drawn true the form also carries each value the page was drawn with, so that only what was typed
    otherwise is sent (App\Http\Controllers\Admin\People\PersonInput::detailsChange()).
--}}
@php
    $address = $person?->postalAddress;
    $contact = $person?->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
    $drawnName = \App\Http\Controllers\Admin\People\PersonInput::DRAWN;
@endphp
@if ($drawn ?? false)
    @if (! ($imported ?? false))
        <input type="hidden" name="{{ $drawnName }}[email]" value="{{ $person?->email ?? '' }}">
        <input type="hidden" name="{{ $drawnName }}[phone]" value="{{ $person?->phone ?? '' }}">
    @endif
    @for ($line = 0; $line < \App\Http\Controllers\Admin\People\PersonInput::ADDRESS_LINES; $line++)
        <input type="hidden" name="{{ $drawnName }}[postalAddress][lines][{{ $line }}]" value="{{ $address->lines[$line] ?? '' }}">
    @endfor
    @foreach (['city', 'region', 'postalCode', 'country'] as $part)
        <input type="hidden" name="{{ $drawnName }}[postalAddress][{{ $part }}]" value="{{ $address?->{$part} ?? '' }}">
    @endforeach
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][name]" value="{{ $contact?->name ?? '' }}">
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][phone]" value="{{ $contact?->phone ?? '' }}">
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][relationship]" value="{{ $relationship }}">
@endif
@if (! ($imported ?? false))
@include('admin.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email for messages', 'type' => 'email', 'autocomplete' => 'off', 'value' => $person?->email ?? ''])
@include('admin.shared.field', ['field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $person?->phone ?? ''])
@endif
<fieldset class="mb-3">
    <legend class="form-label">Postal address</legend>
    @for ($line = 0; $line < \App\Http\Controllers\Admin\People\PersonInput::ADDRESS_LINES; $line++)
        @include('admin.shared.field', ['field' => 'postalAddress.lines.'.$line, 'name' => 'postalAddress[lines]['.$line.']', 'label' => 'Address line '.($line + 1), 'autocomplete' => 'off', 'value' => $address->lines[$line] ?? ''])
    @endfor
    @include('admin.shared.field', ['field' => 'postalAddress.city', 'name' => 'postalAddress[city]', 'label' => 'City', 'autocomplete' => 'off', 'value' => $address?->city ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.region', 'name' => 'postalAddress[region]', 'label' => 'State or region', 'autocomplete' => 'off', 'value' => $address?->region ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.postalCode', 'name' => 'postalAddress[postalCode]', 'label' => 'Postal code', 'autocomplete' => 'off', 'value' => $address?->postalCode ?? ''])
    @include('admin.shared.field', ['field' => 'postalAddress.country', 'name' => 'postalAddress[country]', 'label' => 'Country', 'autocomplete' => 'off', 'hint' => 'Two letters, such as US.', 'value' => $address?->country ?? ''])
</fieldset>
<fieldset class="mb-3">
    <legend class="form-label">Emergency contact</legend>
    @include('admin.shared.field', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Their name', 'autocomplete' => 'off', 'value' => $contact?->name ?? ''])
    @include('admin.shared.field', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Their phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $contact?->phone ?? ''])
    @include('admin.shared.field', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => 'Relationship to the person', 'autocomplete' => 'off', 'value' => $relationship])
</fieldset>
