{{--
    A person's contact details and emergency contact as a form, named as updatePersonDetails names its
    fields (App\Http\Controllers\Portal\Profile\DetailsInput), for the form $form, sent to $action. $person
    is the record it starts from; $own is false for a child's details, kept by their guardian. While the import source is in charge of the details they are shown and
    not offered to change (MIG-25).
--}}
@php
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $own = $own ?? true;
    $relationship = $contact !== null && is_string($contact->relationship) ? $contact->relationship : '';
@endphp
@if ($person->inChargeElsewhere === true)
    <p data-testid="detailsElsewhere">These details are kept in the system the records are being moved from, so they cannot be changed here yet.</p>
    <dl class="row mb-0">
        <dt class="col-5">Email for messages</dt><dd class="col-7">{{ $person->email ?? 'None' }}</dd>
        <dt class="col-5">Phone</dt><dd class="col-7">{{ $person->phone ?? 'None' }}</dd>
        <dt class="col-5">Emergency contact</dt><dd class="col-7">{{ $contact !== null ? $contact->name.', '.$contact->phone : 'None' }}</dd>
    </dl>
@else
    <form method="post" action="{{ $action }}" novalidate data-testid="{{ $form }}Form">
        @csrf
        @method('PATCH')
        @include('portal.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email for messages', 'type' => 'email', 'autocomplete' => 'email', 'hint' => $own ? 'Messages go here. The address you sign in with is set on the security page.' : 'Messages to them go here.', 'value' => $person->email ?? ''])
        @include('portal.shared.field', ['field' => 'phone', 'name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'autocomplete' => 'tel', 'value' => $person->phone ?? ''])
        <fieldset class="mb-3">
            <legend class="form-label">Postal address</legend>
            @for ($line = 0; $line < \App\Http\Controllers\Portal\Profile\DetailsInput::ADDRESS_LINES; $line++)
                @include('portal.shared.field', ['field' => 'postalAddress.lines.'.$line, 'name' => 'postalAddress[lines]['.$line.']', 'label' => 'Line '.($line + 1), 'value' => $address->lines[$line] ?? ''])
            @endfor
            @include('portal.shared.field', ['field' => 'postalAddress.city', 'name' => 'postalAddress[city]', 'label' => 'City', 'value' => $address?->city ?? ''])
            @include('portal.shared.field', ['field' => 'postalAddress.region', 'name' => 'postalAddress[region]', 'label' => 'Region', 'value' => $address?->region ?? ''])
            @include('portal.shared.field', ['field' => 'postalAddress.postalCode', 'name' => 'postalAddress[postalCode]', 'label' => 'Postal code', 'value' => $address?->postalCode ?? ''])
            @include('portal.shared.field', ['field' => 'postalAddress.country', 'name' => 'postalAddress[country]', 'label' => 'Country', 'hint' => 'Its two-letter code.', 'value' => $address?->country ?? ''])
        </fieldset>
        <fieldset class="mb-3">
            <legend class="form-label">Emergency contact</legend>
            @include('portal.shared.field', ['field' => 'emergencyContact.name', 'name' => 'emergencyContact[name]', 'label' => 'Their name', 'value' => $contact?->name ?? ''])
            @include('portal.shared.field', ['field' => 'emergencyContact.phone', 'name' => 'emergencyContact[phone]', 'label' => 'Their phone', 'type' => 'tel', 'value' => $contact?->phone ?? ''])
            @include('portal.shared.field', ['field' => 'emergencyContact.relationship', 'name' => 'emergencyContact[relationship]', 'label' => $own ? 'What they are to you' : 'What they are to your child', 'value' => $relationship])
        </fieldset>
        <button type="submit" class="btn btn-primary">Save the details</button>
    </form>
@endif
