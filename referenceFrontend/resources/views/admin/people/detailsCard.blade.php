{{--
    The Details card of a person's page (ADM-2, MEM-13, MEM-21), in its side column: the email, the phone,
    the postal address, the date of birth, the emergency contact, and when the record was made and last
    changed, each drawn where the API answered it ($person->contactPoints, of the same class, says the
    contact details were given). For a person who signs in, where the read gave the caller their sign-in
    address, Email is that address, and a second line, Email for messages, is drawn only where they set a
    separate address (App\Support\Admin\PersonEmails); otherwise Email is the address the read gave. The
    address they set carries whether it is confirmed. What the import source is in charge of is marked
    Imported (MIG-25); the date of birth is drawn where $birthShown. Edit opens the one form that changes
    them, the person's one Edit, in a modal, for a caller who may make any call of its fields (changePerson, setPersonLegalName,
    changePersonDateOfBirth, setPersonProfileFields and the photos' calls), drawn disabled where they may
    make none. Beside an email address not confirmed, one button sends the confirming link again, with the
    idempotency key $emailLinkKey (SEC-14), for a caller who may send it (sendEmailConfirmationLink).
    Each is drawn disabled for a caller without its permission. The card is the part personDetails, and
    each acts in place (ShowPerson::DETAILS, ShowPerson::EMAIL), its refusal drawn in the card.

    First in the card, where the page read it ($personPhoto, not null), the person's photo (MEM-13): the
    picture as a data: address the page's policy allows, or "No photo.", or the read's refusal. It has no
    press of its own: the photo is changed in Edit, which sets the private photo too, so Edit is enabled for
    a caller who may set that alone. After the emergency contact, the person's values
    of the fields the organization defines for itself, those seen wherever the name is, then those seen
    as contact details are, then those admins keep, each list drawn where the read gave it, each value
    shown by its field's type (App\Support\Admin\ProfileFieldWords::shown()).
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\PersonEmails')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Admin\MembershipWords')
@php
    $profile = $person->contactPoints !== null;
    $imported = $person->inChargeElsewhere === true;
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $separate = PersonEmails::separate($person);
    $emailLines = PersonEmails::signsIn($person)
        ? array_values(array_filter([
            ['label' => 'Email', 'testid' => 'email', 'address' => $person->signInAddress, 'set' => $separate === null && $person->email !== null],
            $separate !== null ? ['label' => 'Email for messages', 'testid' => 'messageEmail', 'address' => $separate, 'set' => true] : null,
        ]))
        : [['label' => 'Email', 'testid' => 'email', 'address' => $person->email, 'set' => true]];
    $ownFields = array_values(array_filter([...($person->nameFields ?? []), ...($person->profileFields ?? []), ...($person->adminFields ?? [])], static fn (\App\ApiClient\ProfileFieldValue $value): bool => \App\Support\Admin\ProfileFieldWords::shown($value) !== ''));
@endphp
<section id="personDetails" data-mh-part class="card" aria-labelledby="detailsTitle" data-testid="details">
    <div class="card-header">
        <h2 class="card-title" id="detailsTitle">Details</h2>
        <div class="card-actions"><x-permitted-action operation="changePerson|setPersonLegalName|changePersonDateOfBirth|setPersonProfileFields|setPersonPhoto|removePersonPhoto|setPersonPrivatePhoto" :relationships="$relationships" label="Edit" testid="editDetails"><a class="btn btn-outline-primary" href="{{ route('admin.people.details.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::DETAILS }}" data-testid="editDetails">Edit</a></x-permitted-action></div>
    </div>
    <div class="card-body">
        @include('admin.shared.formRefusal', ['form' => 'emailLink'])
        @if ($personPhoto !== null)
            <div class="mb-3" data-testid="personPhoto">
                @if ($personPhoto instanceof ShownRefusal)
                    <x-refusal :refusal="$personPhoto" />
                @elseif (is_string($personPhoto))
                    <img class="img-fluid rounded" src="{{ $personPhoto }}" alt="{{ $person->displayName }}'s photo" data-testid="personPicture">
                @else
                    <p class="text-secondary mb-0" data-testid="noPersonPhoto">No photo.</p>
                @endif
            </div>
        @endif
        <dl class="mb-0">
            @if ($profile)
                @foreach ($emailLines as $line)
                    <dt>{{ $line['label'] }}</dt>
                    <dd data-testid="{{ $line['testid'] }}">
                        {{ $line['address'] ?? '—' }}
                        @if ($line['set'])
                            @if ($person->email !== null && $person->emailConfirmed === true)
                                <span class="badge bg-success-lt" data-testid="emailConfirmed">Confirmed</span>
                            @elseif ($person->email !== null && $person->emailConfirmed === false)
                                <span class="badge bg-warning-lt" data-testid="emailNotConfirmed">Not confirmed</span>
                            @endif
                            @if ($imported)
                                <span class="badge bg-secondary-lt" data-testid="imported">Imported</span>
                            @endif
                            @if ($person->email !== null && $person->emailConfirmed === false)
                                <div class="mt-2">
                                    <x-permitted-action operation="sendEmailConfirmationLink" :relationships="$relationships" label="Resend confirmation email" testid="emailLink" small>
                                        <form method="post" action="{{ route('admin.people.emailLink', ['personId' => $person->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::EMAIL }}" data-testid="emailLink">
                                            @csrf
                                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                                            <button type="submit" class="btn btn-outline-primary btn-sm">Resend confirmation email</button>
                                        </form>
                                    </x-permitted-action>
                                </div>
                            @endif
                        @endif
                    </dd>
                @endforeach
                <dt>Phone</dt>
                <dd data-testid="phone">
                    {{ $person->phone ?? '—' }}
                    @if ($imported)
                        <span class="badge bg-secondary-lt">Imported</span>
                    @endif
                </dd>
                <dt>Address</dt>
                <dd data-testid="postalAddress">
                    @if ($address === null)
                        —
                    @else
                        @foreach ($address->lines as $line){{ $line }}<br>@endforeach
                        {{ $address->city }}, {{ $address->region }} {{ $address->postalCode }}<br>
                        {{ $address->country }}
                    @endif
                </dd>
            @endif
            @if ($birthShown)
                <dt>Date of birth</dt>
                <dd data-testid="dateOfBirth">
                    {{ MembershipWords::day($person->dateOfBirth) }}
                    @if ($imported)
                        <span class="badge bg-secondary-lt">Imported</span>
                    @endif
                </dd>
            @endif
            @if ($profile)
                <dt>Emergency contact</dt>
                <dd data-testid="emergencyContact">
                    @if ($contact === null)
                        —
                    @else
                        {{ $contact->name }}, {{ $contact->phone }}@if (is_string($contact->relationship)), {{ $contact->relationship }}@endif
                    @endif
                </dd>
            @endif
            @foreach ($ownFields as $value)
                <dt>{{ $value->name }}</dt>
                <dd data-testid="ownField">{{ \App\Support\Admin\ProfileFieldWords::shown($value) }}</dd>
            @endforeach
            @if ($person->createdAt !== null)
                <dt>Created</dt>
                <dd><x-moment :at="$person->createdAt" /></dd>
                <dt>Updated</dt>
                <dd class="mb-0"><x-moment :at="$person->updatedAt" /></dd>
            @endif
        </dl>
    </div>
</section>
