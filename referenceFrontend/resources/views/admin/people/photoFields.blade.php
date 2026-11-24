{{--
    The two picture groups of a person's Edit (admin.people.editDetails, MEM-13, MEM-18), after its fields and
    saved by its one Save (App\Http\Controllers\Admin\People\ChangePerson, PersonPhotoInput): Photo, then
    Private photo. Each shows the picture on record ($photo, $privatePhoto: a data: address the page's policy
    allows, false for none, the read's refusal, or null where it is not drawn), the kit's one photo field
    (<x-photo-field>, with public/assets/camera.js, which the page loads) with the refusal of that file beside
    it, and, under the photo where the person gave one ($photoRemovable), the tick that removes it, ticked again
    after a refusal where it was ticked. Nothing removes a private photo, so it has no tick. A group the caller
    may not change ($mayChangePhoto, $maySetPrivatePhoto false) is drawn disabled with the kit's sentence, its
    picture not read (null), and nothing of it is sent.
--}}
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Kit\NoPermission')
@php
    $groups = [
        ['legend' => 'Photo', 'testid' => 'photoGroup', 'field' => PersonPhotoInput::PHOTO_FIELD, 'whyOff' => $mayChangePhoto ? null : NoPermission::WORDS, 'picture' => $photo, 'none' => 'No photo.', 'alt' => $person->displayName."'s photo", 'remove' => $photoRemovable],
        ['legend' => 'Private photo', 'testid' => 'privatePhotoGroup', 'field' => PersonPhotoInput::PRIVATE_PHOTO_FIELD, 'whyOff' => match (true) { ! $maySetPrivatePhoto => NoPermission::WORDS, $ownRecord ?? false => "You can't set your own private photo. Another admin can.", default => null }, 'picture' => $privatePhoto, 'none' => 'No private photo.', 'alt' => 'Private photo of '.$person->displayName, 'remove' => false],
    ];
@endphp
@foreach ($groups as $group)
    <fieldset class="mt-3 mb-0" @disabled($group['whyOff'] !== null) data-testid="{{ $group['testid'] }}">
        <legend class="form-label">{{ $group['legend'] }}</legend>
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
        <x-photo-field :id="'details-'.$group['field']" :name="$group['field']" label="Picture" :testid="$group['testid'].'Camera'" camera="environment"
                       :error="$faults->fieldFor('details', $group['field'])" />
        @if ($group['remove'])
            <div class="form-check mt-3 mb-0">
                <input class="form-check-input" type="checkbox" id="details-removePhoto" name="{{ PersonPhotoInput::REMOVE_PHOTO_FIELD }}" value="1" data-testid="removePhoto" @checked($faults->form === 'details' && old(PersonPhotoInput::REMOVE_PHOTO_FIELD) === '1')>
                <label class="form-check-label" for="details-removePhoto">Remove the photo</label>
            </div>
        @endif
    </fieldset>
@endforeach
