{{--
    The Details card of a person's page (ADM-2, MEM-13), in its side column: the email address with whether
    it is confirmed, the phone, the postal address, the date of birth, the emergency contact, and when the
    record was made and last changed, each drawn where the API answered it ($person->contactPoints, of the
    same class, says the contact details were given). What the import source is in charge of is marked
    Imported (MIG-25); the date of birth is drawn where $birthShown. Edit opens the one form that changes
    them, Edit details, in a modal, for a caller who may change the details or correct the name and date of
    birth ($mayEdit). Beside an email address not confirmed, one button sends the confirming link again,
    with the idempotency key $emailLinkKey (SEC-14), for a caller who may change the details ($mayUpdate).
    Each is drawn disabled for a caller without its permission. The card is the part personDetails, and
    each acts in place (ShowPerson::DETAILS, ShowPerson::EMAIL), its refusal drawn in the card.

    First in the card, where the page read it ($personPhoto, not null), the person's photo (MEM-13): the
    picture as a data: address the page's policy allows, or "No photo.", or the read's refusal; a picture
    looked up from Gravatar (photoSource) says so under it. Under it Change the photo and Remove the photo
    for a photo the person gave, or Add a photo, for one from Gravatar or none, each drawn disabled without
    $mayUpdate. Add and
    Change open the photo's form in a modal; Remove is an "are you sure". Each redraws the card
    (ShowPerson::DETAILS), a removal refused drawn in it. After the emergency contact, the person's values
    of the fields the organization defines for itself, those seen wherever the name is, then those seen
    as contact details are, then those admins keep, each list drawn where the read gave it.
--}}
@use('App\ApiClient\PhotoSource')
@use('App\Http\Controllers\Admin\People\SetPersonPhoto')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Admin\MembershipWords')
@php
    $profile = $person->contactPoints !== null;
    $imported = $person->inChargeElsewhere === true;
    $address = $person->postalAddress;
    $contact = $person->emergencyContact;
    $ownFields = array_values(array_filter([...($person->nameFields ?? []), ...($person->profileFields ?? []), ...($person->adminFields ?? [])], static fn (\App\ApiClient\ProfileFieldValue $value): bool => $value->value !== ''));
@endphp
<section id="personDetails" data-mh-part class="card" aria-labelledby="detailsTitle" data-testid="details">
    <div class="card-header">
        <h2 class="card-title" id="detailsTitle">Details</h2>
        <div class="card-actions"><x-permitted-action :when="$mayEdit" label="Edit" testid="editDetails"><a class="btn btn-outline-primary" href="{{ route('admin.people.details.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::DETAILS }}" data-testid="editDetails">Edit</a></x-permitted-action></div>
    </div>
    <div class="card-body">
        @include('admin.shared.formRefusal', ['form' => 'emailLink'])
        @include('admin.shared.formRefusal', ['form' => SetPersonPhoto::FORM])
        @if ($personPhoto !== null)
            @php($fromGravatar = $person->photoSource === PhotoSource::Gravatar)
            <div class="mb-3" data-testid="personPhoto">
                @if ($personPhoto instanceof ShownRefusal)
                    <x-refusal :refusal="$personPhoto" />
                @else
                    @if (is_string($personPhoto))
                        <img class="img-fluid rounded mb-2" src="{{ $personPhoto }}" alt="{{ $person->displayName }}'s photo" data-testid="personPicture">
                        @if ($fromGravatar)
                            <p class="form-hint mb-2" data-testid="personPhotoFromGravatar">From Gravatar</p>
                        @endif
                    @else
                        <p class="text-secondary mb-2" data-testid="noPersonPhoto">No photo.</p>
                    @endif
                    <div class="d-flex flex-wrap gap-2">
                        @if (is_string($personPhoto) && ! $fromGravatar)
                            <x-permitted-action :when="$mayUpdate" label="Change the photo" testid="changePersonPhoto" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.photo.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::DETAILS }}" data-testid="changePersonPhoto">Change the photo</a></x-permitted-action>
                            <x-permitted-action :when="$mayUpdate" label="Remove the photo" testid="removePersonPhoto" small>
                                <x-confirm-action id="removePersonPhoto" testid="removePersonPhoto" label="Remove the photo" small confirm="Remove the photo"
                                                  :title="'Remove '.$person->displayName.'\'s photo?'"
                                                  :action="route('admin.people.photo.remove', ['personId' => $person->id])" method="delete"
                                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::DETAILS"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\People\SetPersonPhoto::FORM, $person->etag)">
                                    <p class="mb-0">It is no longer kept, and no longer shows in the directory or on the page of a class they teach.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        @else
                            <x-permitted-action :when="$mayUpdate" label="Add a photo" testid="addPersonPhoto" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.photo.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::DETAILS }}" data-testid="addPersonPhoto">Add a photo</a></x-permitted-action>
                        @endif
                    </div>
                @endif
            </div>
        @endif
        <dl class="mb-0">
            @if ($profile)
                <dt>Email</dt>
                <dd data-testid="email">
                    {{ $person->email ?? '—' }}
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
                            <x-permitted-action :when="$mayUpdate" label="Resend confirmation email" testid="emailLink" small>
                                <form method="post" action="{{ route('admin.people.emailLink', ['personId' => $person->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::EMAIL }}" data-testid="emailLink">
                                    @csrf
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                                    <button type="submit" class="btn btn-outline-primary btn-sm">Resend confirmation email</button>
                                </form>
                            </x-permitted-action>
                        </div>
                    @endif
                </dd>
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
                <dd data-testid="ownField">{{ $value->value }}</dd>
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
