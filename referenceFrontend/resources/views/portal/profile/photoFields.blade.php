{{--
    The photo on the form of one's own details (portal.profile.edit, docs/design.md MEM-13), under a
    heading of its own after the details' groups, saved by the form's one Save
    (App\Http\Controllers\Portal\Profile\UpdateProfile). The picture the person is shown by now ($photo, a
    data: address the page's policy allows), small, with "From Gravatar" under it where it is their Gravatar
    ($photoFromGravatar), or "No photo."; the kit's one photo field (<x-photo-field>), a file chosen or a
    picture taken with the device's camera, with the refusal of the photo beside it; Remove my photo where
    the photo is one they gave ($photoRemovable); and, where the organization looks pictures up from
    Gravatar ($gravatarOffered), the box Use my Gravatar, ticked as the record has it, which the form marks
    as drawn so it is sent ticked or clear.
--}}
@use('App\Http\Controllers\Portal\Profile\DetailsInput')
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@php
    $photoFault = $faults->fieldFor($form, UpdateProfile::PHOTO_FIELD);
    $gravatarTicked = $faults->form === $form && old(DetailsInput::DRAWN.'.'.DetailsInput::USE_GRAVATAR) !== null
        ? old(DetailsInput::USE_GRAVATAR) === '1'
        : $person->useGravatar === true;
@endphp
<fieldset class="mt-3 mb-0" data-testid="photoGroup">
    <legend class="form-label">Photo</legend>
    <div class="mb-3">
        @if ($photo !== null)
            <img class="mh-form-photo" src="{{ $photo }}" alt="Your photo" data-testid="formPhoto">
            @if ($photoFromGravatar)
                <p class="form-hint mb-0" data-testid="formPhotoFromGravatar">From Gravatar</p>
            @endif
        @else
            <p class="text-secondary mb-0" data-testid="formNoPhoto">No photo.</p>
        @endif
    </div>
    <x-photo-field id="details-photo" :name="UpdateProfile::PHOTO_FIELD" label="Picture" testid="photoCamera" :error="$photoFault" />
    @if ($photoRemovable)
        <div class="form-check mt-3 mb-0">
            <input class="form-check-input" type="checkbox" id="details-removePhoto" name="{{ UpdateProfile::REMOVE_FIELD }}" value="1">
            <label class="form-check-label" for="details-removePhoto">Remove my photo</label>
        </div>
    @endif
    @if ($gravatarOffered)
        <input type="hidden" name="{{ DetailsInput::DRAWN }}[{{ DetailsInput::USE_GRAVATAR }}]" value="{{ $person->useGravatar === true ? '1' : '' }}">
        <div class="form-check mt-3 mb-0">
            <input class="form-check-input" type="checkbox" id="details-useGravatar" name="{{ DetailsInput::USE_GRAVATAR }}" value="1" aria-describedby="details-useGravatar-hint" @checked($gravatarTicked)>
            <label class="form-check-label" for="details-useGravatar">Use my Gravatar</label>
            <div class="form-hint" id="details-useGravatar-hint">When you have no photo here, your picture is looked up from Gravatar by your email address.</div>
        </div>
    @endif
</fieldset>
