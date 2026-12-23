{{--
    The first cards of the Details section of a profile's form (portal.profile.form): Name and contact, then
    Emergency contact, their fields named as changePerson names them (App\Http\Controllers\Portal\Profile\DetailsInput),
    for the form $form. $person is the record they start from; $own is false for a child's details, kept by
    their guardian. The form carries the value of every field it offers as it was drawn under
    DetailsInput::DRAWN, so a field is read only where the form offered it, a name is sent only where it changed and
    a form sent unchanged makes no call; these hidden values are always the record's,
    never what was typed, so after a refusal that saved a part they are those of the record as it now stands.

    Name and contact: where the old member system still keeps the details (MIG-25), a line says which of them
    can't be changed here yet. Then the legal name and the display name. Where an ID check accepted the legal
    name (MEM-13) it is drawn disabled with its value and not sent, saying so, with the check's day where it
    could be read ($acceptedOn). While the old member system keeps the details, the fields changePerson refuses
    for such a record, the legal name, the email address and the phone, are drawn disabled with their value and
    not sent, each saying so; a legal name an ID check accepted keeps that check's hint. Email is a field for a
    child, and for a person with no sign-in: the address their messages go to. A person who signs in has no
    email here: the address they sign in with, and a separate one for messages, are the section Email after the
    form, since each saves apart (POR-9, MEM-21). Then the phone; on one's own form the date of birth, the
    day on record with the line that only an admin can correct it, or None with Add, which opens its own form in
    the modal (portal.profile.dateOfBirth) and redraws the form, since it is given once and is never sent by
    Save (PRM-10), drawn disabled with the reason while the old member system keeps the details; and the postal
    address. Emergency contact: their name, phone and relationship, with the line that none is on record where
    none is. What was typed comes back after a refusal of the form (<x-field>).
--}}
@use('App\Http\Controllers\Portal\Profile\DetailsInput')
@use('App\Http\Controllers\Portal\Profile\ShowDateOfBirthForm')
@use('App\Http\Controllers\Portal\Profile\ShowProfile')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\PersonNames')
@use('App\Support\Portal\EmailLines')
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
    $emailField = ! ($own && $person->signInAddress !== null);
    $emailHint = match (true) {
        $imported => $importedHint,
        $own => 'We send your messages here.',
        default => 'We send their messages here.',
    };
    $drawn = DetailsInput::DRAWN;
@endphp
<input type="hidden" name="{{ $drawn }}[{{ DetailsInput::CONTACT }}]" value="1">
@if (! $imported && ! $locked)
    <input type="hidden" name="{{ $drawn }}[legalName]" value="{{ $person->legalName ?? '' }}">
@endif
@if (! $imported)
    @if ($emailField)
        <input type="hidden" name="{{ $drawn }}[email]" value="{{ $person->email ?? '' }}">
    @endif
    <input type="hidden" name="{{ $drawn }}[phone]" value="{{ $person->phone ?? '' }}">
@endif
<input type="hidden" name="{{ $drawn }}[displayName]" value="{{ $person->displayName }}">
@for ($line = 0; $line < DetailsInput::ADDRESS_LINES; $line++)
    <input type="hidden" name="{{ $drawn }}[postalAddress][lines][{{ $line }}]" value="{{ $address->lines[$line] ?? '' }}">
@endfor
@foreach (['city', 'region', 'postalCode', 'country'] as $addressPart)
    <input type="hidden" name="{{ $drawn }}[postalAddress][{{ $addressPart }}]" value="{{ $address?->{$addressPart} ?? '' }}">
@endforeach
<input type="hidden" name="{{ $drawn }}[emergencyContact][name]" value="{{ $contact?->name ?? '' }}">
<input type="hidden" name="{{ $drawn }}[emergencyContact][phone]" value="{{ $contact?->phone ?? '' }}">
<input type="hidden" name="{{ $drawn }}[emergencyContact][relationship]" value="{{ $relationship }}">
<x-card title="Name and contact" :id="$form.'NameTitle'" testid="details" :level="3">
    @if ($imported)
        <p class="form-hint mb-3" data-testid="detailsElsewhere">{{ $own ? 'Your legal name, date of birth, email and phone are' : 'Their legal name, email and phone are' }} still kept in the old member system, so they can't be changed here yet.</p>
    @endif
    <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" width="long" :value="$person->legalName ?? ''" :required="! $locked && ! $imported" :hint="$legalHint" autocomplete="name" :disabled="$locked || $imported" :maxlength="PersonNames::MAX_LENGTH" />
    <x-field :form="$form" :faults="$faults" field="displayName" :label="PersonNames::DISPLAY_LABEL" width="long" :value="$person->displayName" required :hint="PersonNames::DISPLAY_HINT_CHANGE" autocomplete="nickname" :maxlength="PersonNames::MAX_LENGTH" />
    <x-field-row>
        @if ($emailField)
            <x-field :form="$form" :faults="$faults" field="email" :label="EmailLines::EMAIL" type="email" width="long" :value="$person->email ?? ''" :hint="$emailHint" autocomplete="email" :disabled="$imported" />
        @endif
        <x-field :form="$form" :faults="$faults" field="phone" label="Phone" type="tel" width="medium" :value="$person->phone ?? ''" :hint="$imported ? $importedHint : null" autocomplete="tel" :disabled="$imported" />
    </x-field-row>
    @if ($own)
        <div class="mb-3" data-testid="detailsDateOfBirth">
            <div class="form-label">Date of birth</div>
            @if ($person->dateOfBirth !== null)
                <div>{{ MembershipWords::day($person->dateOfBirth) }}</div>
                <div class="form-hint">Only an admin can correct it.</div>
            @else
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span>None</span>
                    <x-permitted-action :when="! $imported" label="Add" testid="addDateOfBirth" small :words="EmailLines::KEPT_ELSEWHERE">
                        @if ($person->signInAddress !== null)
                            <x-button small :href="route('portal.profile.dateOfBirth')" modal :target="\App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL" testid="addDateOfBirth" aria-label="{{ ShowDateOfBirthForm::TITLE }}">Add</x-button>
                        @else
                            <x-button small :href="route('portal.profile.dateOfBirth')" modal :target="\App\Http\Controllers\Portal\Profile\ShowProfile::DETAILS" testid="addDateOfBirth" aria-label="{{ ShowDateOfBirthForm::TITLE }}">Add</x-button>
                        @endif
                    </x-permitted-action>
                </div>
            @endif
        </div>
    @endif
    <fieldset class="mb-0">
        <legend class="form-label">Postal address</legend>
        @for ($line = 0; $line < DetailsInput::ADDRESS_LINES; $line++)
            <x-field :form="$form" :faults="$faults" :field="'postalAddress.lines.'.$line" :name="'postalAddress[lines]['.$line.']'" :label="'Address line '.($line + 1)" width="long" :value="$address->lines[$line] ?? ''" autocomplete="off" />
        @endfor
        <x-field-row>
            <x-field :form="$form" :faults="$faults" field="postalAddress.city" label="City" width="medium" :value="$address?->city ?? ''" autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="postalAddress.region" label="Region" width="short" :value="$address?->region ?? ''" autocomplete="off" />
            <x-field :form="$form" :faults="$faults" field="postalAddress.postalCode" label="Postal code" width="short" :value="$address?->postalCode ?? ''" autocomplete="off" />
        </x-field-row>
        <x-field :form="$form" :faults="$faults" field="postalAddress.country" label="Country" width="short" :value="$address?->country ?? ''" hint="The two-letter code, such as US." autocomplete="off" />
    </fieldset>
</x-card>
<x-card title="Emergency contact" :id="$form.'ContactTitle'" testid="emergencyContact" :level="3">
    @if ($contact === null)
        <p class="form-hint mb-3" data-testid="noEmergencyContact">{{ $own ? 'You have no emergency contact on record.' : 'They have no emergency contact on record.' }}</p>
    @endif
    <x-field-row>
        <x-field :form="$form" :faults="$faults" field="emergencyContact.name" label="Their name" width="medium" :value="$contact?->name ?? ''" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="emergencyContact.phone" label="Their phone" type="tel" width="medium" :value="$contact?->phone ?? ''" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="emergencyContact.relationship" :label="$own ? 'Their relationship to you' : 'Their relationship to your child'" width="medium" :value="$relationship" autocomplete="off" />
    </x-field-row>
</x-card>
