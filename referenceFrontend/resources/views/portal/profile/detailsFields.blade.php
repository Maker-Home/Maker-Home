{{--
    The fields of a person's legal name and display name, first, then their contact details and emergency
    contact, named as changePerson names them (App\Http\Controllers\Portal\Profile\DetailsInput), for the
    form $form. The form carries the two names it was drawn with, so a name is sent only where it changed. $person is the record
    they start from; $own is false for a child's details, kept by their guardian. Where an ID check
    accepted the legal name (MEM-13) it is drawn disabled with its value and not sent, saying so, with the
    check's day where it could be read ($acceptedOn). While the old member system still keeps the details
    (MIG-25), the fields changePerson refuses for such a record, the legal name, the email address and the
    phone, are drawn disabled with their value and not sent, each saying so; a legal name an ID check
    accepted keeps that check's hint. What was typed comes
    back after a refusal of this form (portal.shared.field). The form around them is the page's
    <x-modal-page> (portal.profile.edit).
--}}
@use('App\Http\Controllers\Portal\Profile\DetailsInput')
@use('App\Support\PersonNames')
@php
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
    $locked = $person->legalNameLocked === true;
    $imported = $person->inChargeElsewhere === true;
    $importedHint = 'Kept in the old member system. It can\'t be changed here yet.';
    $checkedOn = $acceptedOn !== null ? ' on '.$acceptedOn : '';
    $legalHint = match (true) {
        $locked => $own ? 'Checked against your ID'.$checkedOn.'. An admin can change it.' : 'Checked against their ID'.$checkedOn.'. An admin can change it.',
        $imported => $importedHint,
        default => PersonNames::LEGAL_HINT,
    };
    $emailHint = match (true) {
        $imported => $importedHint,
        $own => 'We send messages here. Your sign-in email is set under Sign-in and security.',
        default => 'Messages to them go here.',
    };
@endphp
@if (! $imported)
    <input type="hidden" name="{{ DetailsInput::DRAWN }}[legalName]" value="{{ $person->legalName ?? '' }}">
@endif
<input type="hidden" name="{{ DetailsInput::DRAWN }}[displayName]" value="{{ $person->displayName }}">
@include('portal.shared.field', ['field' => 'legalName', 'name' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'autocomplete' => 'name', 'required' => ! $locked && ! $imported, 'disabled' => $locked || $imported, 'maxlength' => PersonNames::MAX_LENGTH, 'hint' => $legalHint, 'value' => $person->legalName ?? ''])
@include('portal.shared.field', ['field' => 'displayName', 'name' => 'displayName', 'label' => PersonNames::DISPLAY_LABEL, 'autocomplete' => 'nickname', 'required' => true, 'maxlength' => PersonNames::MAX_LENGTH, 'hint' => PersonNames::DISPLAY_HINT_CHANGE, 'value' => $person->displayName])
@include('portal.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email for messages', 'type' => 'email', 'autocomplete' => 'email', 'disabled' => $imported, 'hint' => $emailHint, 'value' => $person->email ?? ''])
@include('portal.shared.field', ['field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'tel', 'disabled' => $imported, 'hint' => $imported ? $importedHint : null, 'value' => $person->phone ?? ''])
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
