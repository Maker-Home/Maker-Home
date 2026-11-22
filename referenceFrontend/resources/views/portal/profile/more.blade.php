{{--
    Two cards of the person's own profile (App\Http\Controllers\Portal\Profile\ShowProfile). Their photo, to
    look at, with nothing to press: the picture ($photo, a data: address the page's policy allows), with
    "From Gravatar" under it for a picture looked up from Gravatar ($person->photoSource), or "No photo.";
    a read of it the API refused ($photoRefused) is drawn in the card. Under it, where the organization has
    one, their private photo ($privatePhoto, a data: address alike), labeled, or the API's refusal of its
    read ($privatePhotoRefused); with none, nothing. The photo is changed on the form of their details
    (portal.profile.edit), whose save redraws this card (ShowProfile::DETAILS). Then their values of the
    fields the organization defines for itself ($fieldValues), with Edit, which opens its form's own page
    in a modal, whose save redraws that card in place (ShowProfile::FIELDS, public/assets/parts.js).
--}}
@use('App\ApiClient\PhotoSource')
<x-card title="Your photo" id="photoTitle" part="profilePhoto" testid="photo">
    @if ($photoRefused !== null)
        <x-refusal :refusal="$photoRefused" />
    @elseif ($photo !== null)
        <img @class(['img-fluid', 'rounded', 'mb-2' => $person->photoSource === PhotoSource::Gravatar]) src="{{ $photo }}" alt="Your photo" data-testid="ownPhoto">
        @if ($person->photoSource === PhotoSource::Gravatar)
            <p class="form-hint mb-0" data-testid="photoFromGravatar">From Gravatar</p>
        @endif
    @else
        <p class="text-secondary mb-0" data-testid="noPhoto">No photo.</p>
    @endif
    @if ($privatePhotoRefused !== null)
        <x-refusal :refusal="$privatePhotoRefused" />
    @elseif ($privatePhoto !== null)
        <figure class="mt-3 mb-0" data-testid="privatePhoto">
            <figcaption class="form-label">Private photo</figcaption>
            <img class="mh-private-photo" src="{{ $privatePhoto }}" alt="Your private photo">
        </figure>
    @endif
</x-card>
<x-card title="More about you" id="moreTitle" part="profileFields" testid="profileFields">
    @if ($fieldValues === [])
        <x-empty icon="user" testid="noProfileFields">
            Nothing more about you is on record.
            <x-slot:action><a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile.fields.edit') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::FIELDS }}">Add details</a></x-slot:action>
        </x-empty>
    @else
        <dl class="row">
            @foreach ($fieldValues as $value)
                <dt class="col-12 col-sm-5">{{ $value->name }}</dt>
                <dd class="col-12 col-sm-7" data-testid="profileFieldValue">{{ $value->value }}</dd>
            @endforeach
        </dl>
        <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile.fields.edit') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::FIELDS }}" data-testid="editProfileFields">Edit</a>
    @endif
</x-card>
