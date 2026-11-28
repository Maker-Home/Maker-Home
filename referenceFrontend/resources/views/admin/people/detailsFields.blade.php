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
    here. Otherwise it is Email, the address the read gave. With $confirmation true, under the email field,
    whether the address on record is confirmed, where it has one and the read says.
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
<x-field :form="$form" :faults="$faults" field="email" :label="$signsIn ? 'Email for messages' : 'Email'" type="email" :value="$emailValue" :hint="$emailHint" :no-permission="$noPermission" autocomplete="off" :disabled="$isImported" />
@if (($confirmation ?? false) && $emailValue !== '' && $person?->emailConfirmed !== null)
    <div class="mb-3" data-testid="emailState">
        @if ($person->emailConfirmed)
            <x-status tone="success" data-testid="emailConfirmed">Email confirmed</x-status>
        @else
            <x-status tone="warning" data-testid="emailNotConfirmed">Email not confirmed</x-status>
        @endif
    </div>
@endif
<x-field :form="$form" :faults="$faults" field="phone" label="Phone" type="tel" :value="$person?->phone ?? ''" :hint="$isImported ? 'Imported' : null" :no-permission="$noPermission" autocomplete="off" :disabled="$isImported" />
<fieldset class="mb-3">
    <legend class="form-label">Address</legend>
    @for ($line = 0; $line < $lines; $line++)
        <x-field :form="$form" :faults="$faults" :field="'postalAddress.lines.'.$line" :name="'postalAddress[lines]['.$line.']'" :label="'Address line '.($line + 1)" :value="$address->lines[$line] ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    @endfor
    <x-field :form="$form" :faults="$faults" field="postalAddress.city" label="City" :value="$address?->city ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="postalAddress.region" label="State or region" :value="$address?->region ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="postalAddress.postalCode" label="Postal code" :value="$address?->postalCode ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="postalAddress.country" label="Country" :value="$address?->country ?? ''" hint="Two letters, such as US." :no-permission="$noPermission" autocomplete="off" />
</fieldset>
<fieldset class="mb-3">
    <legend class="form-label">Emergency contact</legend>
    <x-field :form="$form" :faults="$faults" field="emergencyContact.name" label="Name" :value="$contact?->name ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="emergencyContact.phone" label="Phone" type="tel" :value="$contact?->phone ?? ''" :hint="null" :no-permission="$noPermission" autocomplete="off" />
    <x-field :form="$form" :faults="$faults" field="emergencyContact.relationship" label="Relationship" :value="$relationship" :hint="null" :no-permission="$noPermission" autocomplete="off" />
</fieldset>
