{{--
    A person's contact details as form fields, named as the people operations name them, for the form
    $form: the email address, the phone, the postal address and the emergency contact. $person is the
    record they start from, or null for a new person. The address takes two lines, and a third where the
    record holds one. With $imported true the email address and the phone, which the import source is in
    charge of, are drawn disabled and marked Imported, so the form does not send them (MIG-25). With $drawn
    true the form also carries each value the page was drawn with, so that only what was typed otherwise is
    sent (App\Http\Controllers\Admin\People\PersonInput::detailsChange()). With $noPermission true every
    field is drawn disabled with its value and the kit's sentence, for a person who may not change them,
    and the form sends none of them. For a person who signs in, where the read gave their sign-in address,
    the email field is Email for messages: their separate address, empty where they have none, so emptied
    it sends their messages to the address they sign in with (MEM-21); the sign-in address is never a field
    here. Otherwise it is Email, the address the read gave.
--}}
@php
    $address = $person?->postalAddress;
    $contact = $person?->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
    $drawnName = \App\Http\Controllers\Admin\People\PersonInput::DRAWN;
    $lines = min(\App\Http\Controllers\Admin\People\PersonInput::ADDRESS_LINES, max(2, count($address->lines ?? [])));
    $isImported = $imported ?? false;
    $noPermission = (bool) ($noPermission ?? false);
    $signsIn = $person !== null && \App\Support\Admin\PersonEmails::signsIn($person);
    $emailValue = $signsIn ? \App\Support\Admin\PersonEmails::separate($person) ?? '' : $person?->email ?? '';
    $emailHint = match (true) {
        $isImported => 'Imported',
        $signsIn => 'Leave empty to send messages to the email they sign in with.',
        default => null,
    };
@endphp
@if ($drawn ?? false)
    @if (! $isImported)
        <input type="hidden" name="{{ $drawnName }}[email]" value="{{ $emailValue }}">
        <input type="hidden" name="{{ $drawnName }}[phone]" value="{{ $person?->phone ?? '' }}">
    @endif
    @for ($line = 0; $line < $lines; $line++)
        <input type="hidden" name="{{ $drawnName }}[postalAddress][lines][{{ $line }}]" value="{{ $address->lines[$line] ?? '' }}">
    @endfor
    @foreach (['city', 'region', 'postalCode', 'country'] as $part)
        <input type="hidden" name="{{ $drawnName }}[postalAddress][{{ $part }}]" value="{{ $address?->{$part} ?? '' }}">
    @endforeach
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][name]" value="{{ $contact?->name ?? '' }}">
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][phone]" value="{{ $contact?->phone ?? '' }}">
    <input type="hidden" name="{{ $drawnName }}[emergencyContact][relationship]" value="{{ $relationship }}">
@endif
@include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'email', 'name' => 'email', 'label' => $signsIn ? 'Email for messages' : 'Email', 'type' => 'email', 'autocomplete' => 'off', 'value' => $emailValue, 'disabled' => $isImported, 'hint' => $emailHint])
@include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $person?->phone ?? '', 'disabled' => $isImported, 'hint' => $isImported ? 'Imported' : null])
<fieldset class="mb-3">
    <legend class="form-label">Address</legend>
    @for ($line = 0; $line < $lines; $line++)
        @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'postalAddress.lines.'.$line, 'name' => 'postalAddress[lines]['.$line.']', 'label' => 'Address line '.($line + 1), 'autocomplete' => 'off', 'value' => $address->lines[$line] ?? '', 'disabled' => false, 'hint' => null])
    @endfor
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'postalAddress.city', 'name' => 'postalAddress[city]', 'label' => 'City', 'autocomplete' => 'off', 'value' => $address?->city ?? '', 'disabled' => false, 'hint' => null])
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'postalAddress.region', 'name' => 'postalAddress[region]', 'label' => 'State or region', 'autocomplete' => 'off', 'value' => $address?->region ?? '', 'disabled' => false, 'hint' => null])
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'postalAddress.postalCode', 'name' => 'postalAddress[postalCode]', 'label' => 'Postal code', 'autocomplete' => 'off', 'value' => $address?->postalCode ?? '', 'disabled' => false, 'hint' => null])
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'postalAddress.country', 'name' => 'postalAddress[country]', 'label' => 'Country', 'autocomplete' => 'off', 'hint' => 'Two letters, such as US.', 'value' => $address?->country ?? '', 'disabled' => false])
</fieldset>
<fieldset class="mb-3">
    <legend class="form-label">Emergency contact</legend>
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Name', 'autocomplete' => 'off', 'value' => $contact?->name ?? '', 'disabled' => false, 'hint' => null])
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'off', 'value' => $contact?->phone ?? '', 'disabled' => false, 'hint' => null])
    @include('admin.shared.field', ['noPermission' => $noPermission, 'field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => 'Relationship', 'autocomplete' => 'off', 'value' => $relationship, 'disabled' => false, 'hint' => null])
</fieldset>
