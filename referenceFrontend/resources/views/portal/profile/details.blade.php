{{--
    A person's contact details and emergency contact as they are on record, to read: two cards of the
    page's grid. $person is the record `readPerson` answered; $own is false for a child's details, kept by
    their guardian; $edit is the address of the form that changes them, which the page's header leads to.
    While the old member system still keeps the details (MIG-25), a line says which of them can't be
    changed here yet. The two cards are the parts profileDetails and profileContact, which a change of the
    details redraws in place (ShowProfile::DETAILS, ShowChild::DETAILS); Add one opens the form in the
    modal and names the parts of the page it stands on.
--}}
@php
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) && $contact->relationship !== '' ? $contact->relationship : null;
    $region = $address !== null ? trim($address->city.', '.trim($address->region.' '.$address->postalCode), ', ') : '';
@endphp
<x-card :title="$own ? 'Your contact details' : 'Their contact details'" id="detailsTitle" part="profileDetails" testid="details">
    @if ($person->inChargeElsewhere === true)
        <p class="text-secondary" data-testid="detailsElsewhere">{{ $own ? 'Your' : 'Their' }} legal name, date of birth, email and phone are still kept in the old member system, so they can't be changed here yet.</p>
    @endif
    <dl class="row mb-0">
        <dt class="col-12 col-sm-5">Email for messages</dt>
        <dd class="col-12 col-sm-7" data-testid="detailsEmail">{{ $person->email ?? 'None' }}</dd>
        <dt class="col-12 col-sm-5">Phone</dt>
        <dd class="col-12 col-sm-7" data-testid="detailsPhone">{{ $person->phone ?? 'None' }}</dd>
        <dt class="col-12 col-sm-5">Postal address</dt>
        <dd class="col-12 col-sm-7 mb-0" data-testid="detailsAddress">
            @if ($address === null)
                None
            @else
                @foreach ($address->lines as $addressLine)
                    <span class="d-block">{{ $addressLine }}</span>
                @endforeach
                @if ($region !== '')
                    <span class="d-block">{{ $region }}</span>
                @endif
                <span class="d-block">{{ $address->country }}</span>
            @endif
        </dd>
    </dl>
</x-card>
<x-card title="Emergency contact" id="contactTitle" part="profileContact" testid="emergencyContact">
    @if ($contact === null)
        <x-empty icon="user" testid="noEmergencyContact">
            {{ $own ? 'You have no emergency contact on record.' : 'They have no emergency contact on record.' }}
            <x-slot:action>
                @if ($own)
                    <a class="btn btn-outline-primary btn-sm" href="{{ $edit }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::DETAILS }}">Add one</a>
                @else
                    <a class="btn btn-outline-primary btn-sm" href="{{ $edit }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowChild::DETAILS }}">Add one</a>
                @endif
            </x-slot:action>
        </x-empty>
    @else
        <dl class="row mb-0">
            <dt class="col-12 col-sm-5">Name</dt>
            <dd class="col-12 col-sm-7">{{ $contact->name }}</dd>
            <dt class="col-12 col-sm-5">Phone</dt>
            <dd @class(['col-12', 'col-sm-7', 'mb-0' => $relationship === null])><a href="tel:{{ $contact->phone }}">{{ $contact->phone }}</a></dd>
            @if ($relationship !== null)
                <dt class="col-12 col-sm-5">{{ $own ? 'Their relationship to you' : 'Their relationship to your child' }}</dt>
                <dd class="col-12 col-sm-7 mb-0">{{ $relationship }}</dd>
            @endif
        </dl>
    @endif
</x-card>
