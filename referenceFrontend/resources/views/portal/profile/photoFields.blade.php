{{--
    The card Photo of the Details section of one's own profile, which is its form (portal.profile.form,
    docs/design.md MEM-13, MEM-18), beside the details, saved by the head's one Save
    (App\Http\Controllers\Portal\Profile\UpdateProfile). The picture the person is shown by now ($photo, a
    data: address the page's policy allows), small, or "No photo.", or the API's refusal of its read
    ($photoRefused); the kit's one picture field (<x-field :picture=...>), a file chosen or a picture taken with the
    device's camera, with the refusal of the photo beside it; Remove my photo wherever they have a picture
    ($photoRemovable), ticked again after a refusal where it was ticked; and, where the organization looks
    pictures up from Gravatar ($gravatarOffered), the box Use my Gravatar, ticked as the record has it, which
    the form marks as drawn with its value so it is sent ticked or clear where it changed. Under them, where
    the organization has one, their private photo ($privatePhoto, a data: address alike), labeled, to look at
    alone, since only the organization sets it, or the API's refusal of its read ($privatePhotoRefused); with
    none, nothing.
--}}
@use('App\Http\Controllers\Portal\Profile\DetailsInput')
@use('App\Http\Controllers\Portal\Profile\UpdateProfile')
@php
    $photoFault = $faults->fieldFor($form, UpdateProfile::PHOTO_FIELD);
    $gravatarTicked = $faults->form === $form && old(DetailsInput::DRAWN.'.'.DetailsInput::USE_GRAVATAR) !== null
        ? old(DetailsInput::USE_GRAVATAR) === '1'
        : $person->useGravatar === true;
@endphp
<x-card title="Photo" id="photoTitle" testid="photoGroup" :level="3">
    <div class="mb-3">
        @if ($photoRefused !== null)
            <x-refusal :refusal="$photoRefused" />
        @elseif ($photo !== null)
            <img class="mh-form-photo" src="{{ $photo }}" alt="Your photo" data-testid="formPhoto">
        @else
            <p class="text-secondary mb-0" data-testid="formNoPhoto">No photo.</p>
        @endif
    </div>
    <x-field id="details-photo" :field="UpdateProfile::PHOTO_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::PersonPhoto" camera-testid="photoCamera" hint="A PNG, JPEG, GIF or WebP picture." :error="$photoFault" />
    @if ($photoRemovable)
        <div class="mt-3">
            <x-field :form="$form" :faults="$faults" :field="UpdateProfile::REMOVE_FIELD" id="details-removePhoto" label="Remove my photo" type="checkbox" />
        </div>
    @endif
    @if ($gravatarOffered)
        <input type="hidden" name="{{ DetailsInput::DRAWN }}[{{ DetailsInput::USE_GRAVATAR }}]" value="{{ $person->useGravatar === true ? '1' : '' }}">
        <div class="mt-3">
            <x-field :field="DetailsInput::USE_GRAVATAR" id="details-useGravatar" label="Use my Gravatar" type="checkbox" :checked="$gravatarTicked"
                     hint="When you have no photo here, your picture is looked up from Gravatar by your email address." />
        </div>
    @endif
    @if ($privatePhotoRefused !== null)
        <div class="mt-3"><x-refusal :refusal="$privatePhotoRefused" /></div>
    @elseif ($privatePhoto !== null)
        <figure class="mt-3 mb-0" data-testid="privatePhoto">
            <figcaption class="form-label">Private photo</figcaption>
            <img class="mh-private-photo" src="{{ $privatePhoto }}" alt="Your private photo">
        </figure>
    @endif
</x-card>
