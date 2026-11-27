{{--
    A person's contact details and emergency contact as they are on record, to read: two cards of the
    page's grid. $person is the record `readPerson` answered; $own is false for a child's details, kept by
    their guardian; $edit is the address of the form that changes them, which the page's header leads to.
    While the old member system still keeps the details (MIG-25), a line says which of them can't be
    changed here yet. The two cards are the parts profileDetails and profileContact, which a change of the
    details redraws in place (ShowProfile::DETAILS, ShowChild::DETAILS); Add one opens the form in the
    modal and names the parts of the page it stands on.

    The first lines are the display name, which says that it is what other people see, and the legal name
    where the record gives one (App\Support\PersonNames), so that a person finds on their profile the names
    the form changes. Then comes Email (App\Support\Portal\EmailLines). On one's own profile, for a person who signs in,
    it is the address they sign in with, and its Change leads to the page that changes it, a page of its own
    since it asks for the password ($changeEmail). Under it either the link Send messages to a different
    address, which opens its form in the modal (portal.profile.messageEmail), or, where they set one, the
    line Email for messages, marked Not confirmed with where the messages go meanwhile until its link is
    opened, with Change, the same modal, and Remove, which asks first (<x-confirm-action>) and then acts in
    place with the record's tag ($removeEtag), its refusal drawn in this card. While the old member system keeps the details, the link,
    Change and Remove are drawn disabled with the reason. A child's line, and that of a person with no
    sign-in, is the address set for their messages, changed on the form of the details.
--}}
@use('App\Http\Controllers\Portal\Profile\RemoveMessageEmail')
@use('App\Support\PersonNames')
@use('App\Http\Controllers\Portal\Profile\ShowDateOfBirthForm')
@use('App\Http\Controllers\Portal\Profile\ShowMessageEmailForm')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\EmailLines')
@php
    $signsIn = $own && $person->signInAddress !== null;
    $forMessages = $own ? EmailLines::forMessages($person) : null;
    $kept = $person->inChargeElsewhere === true;
    $messageForm = route('portal.profile.messageEmail');
    $removeRefusal = $own ? $faults->refusalFor(RemoveMessageEmail::FORM) : null;
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $relationship = $contact !== null && is_string($contact->relationship) && $contact->relationship !== '' ? $contact->relationship : null;
    $region = $address !== null ? trim($address->city.', '.trim($address->region.' '.$address->postalCode), ', ') : '';
@endphp
<x-card :title="$own ? 'Your details' : 'Their details'" id="detailsTitle" part="profileDetails" testid="details">
    @if ($person->inChargeElsewhere === true)
        <p class="text-secondary" data-testid="detailsElsewhere">{{ $own ? 'Your' : 'Their' }} legal name, date of birth, email and phone are still kept in the old member system, so they can't be changed here yet.</p>
    @endif
    @if ($removeRefusal !== null)
        <x-refusal :refusal="$removeRefusal" />
    @endif
    <dl class="row mb-0">
        <dt class="col-12 col-sm-5">{{ PersonNames::DISPLAY_LABEL }}</dt>
        <dd class="col-12 col-sm-7" data-testid="detailsDisplayName">
            <span class="text-break">{{ $person->displayName }}</span>
            <div class="text-secondary small">{{ PersonNames::DISPLAY_HINT_CHANGE }}</div>
        </dd>
        @if (is_string($person->legalName) && $person->legalName !== '')
            <dt class="col-12 col-sm-5">{{ PersonNames::LEGAL_LABEL }}</dt>
            <dd class="col-12 col-sm-7" data-testid="detailsLegalName"><span class="text-break">{{ $person->legalName }}</span></dd>
        @endif
        <dt class="col-12 col-sm-5">{{ EmailLines::EMAIL }}</dt>
        <dd class="col-12 col-sm-7" data-testid="detailsEmail">
            <span class="text-break">{{ ($own ? EmailLines::email($person) : $person->email) ?? 'None' }}</span>
            @if ($signsIn)
                <a class="btn btn-outline-primary btn-sm ms-2" href="{{ $changeEmail }}" data-testid="changeEmail">Change</a>
            @endif
            @if ($signsIn && $forMessages === null)
                <div class="mt-1">
                    <x-permitted-action :when="! $kept" :label="ShowMessageEmailForm::TITLE" testid="addMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                        <a href="{{ $messageForm }}" data-mh-modal data-mh-target="profileDetails" data-testid="addMessageEmail">{{ ShowMessageEmailForm::TITLE }}</a>
                    </x-permitted-action>
                </div>
            @endif
        </dd>
        @if ($forMessages !== null)
            <dt class="col-12 col-sm-5">{{ EmailLines::FOR_MESSAGES }}</dt>
            <dd class="col-12 col-sm-7" data-testid="detailsEmailForMessages">
                <span class="text-break">{{ $forMessages }}</span>
                @if (EmailLines::waits($person))
                    <span class="badge bg-warning-lt" data-testid="emailNotConfirmed">{{ EmailLines::NOT_CONFIRMED }}</span>
                    <div class="text-secondary" data-testid="emailWaiting">{{ EmailLines::waiting($person->signInAddress ?? '', $forMessages) }}</div>
                @endif
                <div class="d-flex flex-wrap gap-2 mt-1">
                    <x-permitted-action :when="! $kept" label="Change" testid="changeMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                        <a class="btn btn-outline-primary btn-sm" href="{{ $messageForm }}" data-mh-modal data-mh-target="profileDetails" data-testid="changeMessageEmail">Change</a>
                    </x-permitted-action>
                    <x-permitted-action :when="! $kept" label="Remove" testid="removeMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                        <x-confirm-action id="removeMessageEmail" testid="removeMessageEmail" label="Remove" :title="'Remove '.$forMessages.'?'" confirm="Remove" method="delete" small
                                          :action="route('portal.profile.messageEmail.remove')" target="profileDetails" :etag="$removeEtag">
                            <p class="mb-0">Your messages go to the address you sign in with again. To use this address for messages later, add it again and confirm it.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                </div>
            </dd>
        @endif
        <dt class="col-12 col-sm-5">Phone</dt>
        <dd class="col-12 col-sm-7" data-testid="detailsPhone">{{ $person->phone ?? 'None' }}</dd>
        <dt class="col-12 col-sm-5">Postal address</dt>
        <dd @class(['col-12', 'col-sm-7', 'mb-0' => ! $own]) data-testid="detailsAddress">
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
        @if ($own)
            <dt class="col-12 col-sm-5">Date of birth</dt>
            <dd class="col-12 col-sm-7 mb-0" data-testid="detailsDateOfBirth">
                @if ($person->dateOfBirth !== null)
                    {{ MembershipWords::day($person->dateOfBirth) }}
                @else
                    None
                    <x-permitted-action :when="! $kept" label="Add" testid="addDateOfBirth" small class="ms-2" :words="EmailLines::KEPT_ELSEWHERE">
                        <a class="btn btn-outline-primary btn-sm ms-2" href="{{ route('portal.profile.dateOfBirth') }}" data-mh-modal data-mh-target="profileDetails" data-testid="addDateOfBirth" aria-label="{{ ShowDateOfBirthForm::TITLE }}">Add</a>
                    </x-permitted-action>
                @endif
            </dd>
        @endif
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
