{{--
    The two picture cards of the Details section of a person's page (admin.people.detailsSection, MEM-13,
    MEM-18), beside its fields and saved by the head's one Save (App\Http\Controllers\Admin\People\ChangePerson,
    PersonPhotoInput): Photo, then Private photo. Each shows the picture the page read ($personPhoto,
    $privatePhoto: a data: address the page's policy allows, false for none, the read's refusal, or null where
    the caller may not read it and no picture is drawn), at the size the kit draws a person's photo on a form
    (mh-form-photo), then the kit's one picture field (<x-field :picture=...>, with Take a picture) with the refusal of that file beside it, and, under the photo where the person gave one
    ($photoRemovable), the tick that removes it, ticked again after a refusal where it had been ticked. Nothing
    removes a private photo, so it has no tick. A group the caller may not change ($mayChangePhoto,
    $maySetPrivatePhoto false, or the caller's own private photo) is drawn disabled with the kit's sentence,
    and nothing of it is sent. The Photo card is drawn where the page read the photo or the caller may set it;
    the Private photo card where the page read it or the caller may set it.
--}}
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $groups = array_filter([
        $personPhoto !== null || $mayChangePhoto ? ['legend' => 'Photo', 'testid' => 'photoGroup', 'field' => PersonPhotoInput::PHOTO_FIELD, 'whyOff' => $mayChangePhoto ? null : NoPermission::WORDS, 'picture' => $personPhoto, 'none' => 'No photo.', 'alt' => $person->displayName."'s photo", 'remove' => $photoRemovable] : null,
        $privatePhoto !== null || $maySetPrivatePhoto ? ['legend' => 'Private photo', 'testid' => 'privatePhotoGroup', 'field' => PersonPhotoInput::PRIVATE_PHOTO_FIELD, 'whyOff' => match (true) { ! $maySetPrivatePhoto => NoPermission::WORDS, $ownRecord => "You can't set your own private photo. Another admin can.", default => null }, 'picture' => $privatePhoto, 'none' => 'No private photo.', 'alt' => 'Private photo of '.$person->displayName, 'remove' => false] : null,
    ]);
@endphp
@foreach ($groups as $group)
    <x-card :title="$group['legend']" :id="$group['testid'].'Title'" :testid="$group['testid']" :level="3">
        <fieldset class="mb-0" @disabled($group['whyOff'] !== null)>
            <legend class="visually-hidden">{{ $group['legend'] }}</legend>
            @if ($group['whyOff'] !== null)
                <div class="form-hint mb-3" data-testid="{{ $group['testid'] }}NoPermission">{{ $group['whyOff'] }}</div>
            @endif
            @if ($group['picture'] !== null)
                <div class="mb-3">
                    @if ($group['picture'] instanceof ShownRefusal)
                        <x-refusal :refusal="$group['picture']" />
                    @elseif (is_string($group['picture']))
                        <img class="mh-form-photo" src="{{ $group['picture'] }}" alt="{{ $group['alt'] }}" data-testid="{{ $group['testid'] }}Picture">
                    @else
                        <p class="text-secondary mb-0" data-testid="{{ $group['testid'] }}None">{{ $group['none'] }}</p>
                    @endif
                </div>
            @endif
            <x-field :id="'details-'.$group['field']" :field="$group['field']" label="Picture" type="file" :picture="\App\Enums\PictureField::PersonPhoto" camera="environment" :camera-testid="$group['testid'].'Camera'" hint="A PNG, JPEG, GIF or WebP picture."
                     :error="$faults->fieldFor('details', $group['field'])" />
            @if ($group['remove'])
                <div class="mt-3">
                    <x-field form="details" :faults="$faults" :field="PersonPhotoInput::REMOVE_PHOTO_FIELD" label="Remove the photo" type="checkbox" testid="removePhoto" />
                </div>
            @endif
        </fieldset>
    </x-card>
@endforeach
