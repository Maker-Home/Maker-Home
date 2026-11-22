{{--
    Two cards of the person's own profile (App\Http\Controllers\Portal\Profile\ShowProfile): their photo
    ($photo, a data: address the page's policy allows), with Change the photo, which opens its form's own
    page in a modal, and Remove the photo, an "are you sure"; for a picture looked up from Gravatar
    ($person->photoSource), "From Gravatar" under it and Add a photo, since there is nothing of theirs to
    remove; or, with none, Add a photo. Where the organization looks pictures up from Gravatar
    ($gravatarOffered), the box Use my Gravatar, ticked as the record has it, saved by its button in place
    (SetGravatar), with the record's version tag. A read of the photo the API refused ($photoRefused), or a
    removal or a choice of the box it refused, is drawn in the card. Under it, where
    the organization has one, their private photo ($privatePhoto, a data: address alike), labeled,
    with nothing to press, or the API's refusal of its read ($privatePhotoRefused); with none, nothing. Then their values
    of the fields the organization defines for itself ($fieldValues), with Edit, which opens its form's
    own page in a modal. The two cards are the parts ShowProfile::PHOTO and ShowProfile::FIELDS, which
    their forms' saves, and Remove the photo, redraw in place (public/assets/parts.js). Remove the photo
    carries the record's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@use('App\ApiClient\PhotoSource')
@use('App\Http\Controllers\Portal\Profile\SetGravatar')
@use('App\Http\Controllers\Portal\Profile\SetPhoto')
<x-card title="Your photo" id="photoTitle" part="profilePhoto" testid="photo">
    @if ($faults->refusalFor(SetPhoto::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(SetPhoto::FORM)" />
    @endif
    @if ($faults->refusalFor(SetGravatar::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(SetGravatar::FORM)" />
    @endif
    @if ($photoRefused !== null)
        <x-refusal :refusal="$photoRefused" />
    @elseif ($photo !== null && $person->photoSource === PhotoSource::Gravatar)
        <img class="img-fluid rounded mb-2" src="{{ $photo }}" alt="Your photo" data-testid="ownPhoto">
        <p class="form-hint mb-3" data-testid="photoFromGravatar">From Gravatar</p>
        <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile.photo.edit') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::PHOTO }}" data-testid="addPhoto">Add a photo</a>
    @elseif ($photo !== null)
        <img class="img-fluid rounded mb-3" src="{{ $photo }}" alt="Your photo" data-testid="ownPhoto">
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile.photo.edit') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::PHOTO }}" data-testid="changePhoto">Change the photo</a>
            <x-confirm-action id="removePhoto" testid="removePhoto" label="Remove the photo" title="Remove your photo?" small
                              confirm="Remove the photo" :action="route('portal.profile.photo.remove')" method="delete" :target="\App\Http\Controllers\Portal\Profile\ShowProfile::PHOTO"
                              :etag="\App\Support\Admin\RecordTags::forForm(request(), SetPhoto::FORM, $person->etag)">
                <p class="mb-0">It is no longer kept, and no longer shows on the page of a class you teach.</p>
            </x-confirm-action>
        </div>
    @else
        <x-empty icon="user" testid="noPhoto">
            You have no photo.
            <x-slot:action><a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile.photo.edit') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::PHOTO }}">Add a photo</a></x-slot:action>
        </x-empty>
    @endif
    @if ($gravatarOffered)
        <form class="mt-3" method="post" action="{{ route('portal.profile.gravatar.set') }}" data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::PHOTO }}" data-testid="gravatarForm">
            @csrf
            @method('PUT')
            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), SetGravatar::FORM, $person->etag)" />
            <div class="form-check mb-1">
                <input class="form-check-input" type="checkbox" id="useGravatar" name="{{ SetGravatar::USE_FIELD }}" value="1" aria-describedby="useGravatar-hint" @checked($person->useGravatar === true)>
                <label class="form-check-label" for="useGravatar">Use my Gravatar</label>
                <div class="form-hint" id="useGravatar-hint">When you have no photo here, your picture is looked up from Gravatar by your email address.</div>
            </div>
            <button type="submit" class="btn btn-outline-primary btn-sm">Save</button>
        </form>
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
