{{--
    The side of a new person's page (admin.people.detailsSection with no person, ADM-2): the Photo card, the
    kit's one picture field (<x-field :picture=...>, with Take a picture), whose picture
    is sent after the person is made as the person's page sends it (setPersonPhoto, App\Http\Controllers\Admin\People\CreatePerson),
    drawn disabled with the kit's sentence where the caller may not set it ($photoWhyOff); the Private photo
    card, as the person's page draws it, sent after the person is made (setPersonPrivatePhoto), drawn disabled
    so where $privatePhotoWhyOff says; and What happens next, one line on what Create leads to.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
<x-card title="Photo" id="photoGroupTitle" testid="photoGroup" :level="3">
    <fieldset class="mb-0" @disabled($photoWhyOff !== null)>
        <legend class="visually-hidden">Photo</legend>
        @if ($photoWhyOff !== null)
            <div class="form-hint mb-3" data-testid="photoGroupNoPermission">{{ $photoWhyOff }}</div>
        @endif
        <x-field :id="'details-'.PersonPhotoInput::PHOTO_FIELD" :field="PersonPhotoInput::PHOTO_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::PersonPhoto" camera="environment" camera-testid="photoGroupCamera" hint="A PNG, JPEG, GIF or WebP picture."
                 :error="$faults->fieldFor(CreatePerson::FORM, PersonPhotoInput::PHOTO_FIELD)" />
    </fieldset>
</x-card>
<x-card title="Private photo" id="privatePhotoGroupTitle" testid="privatePhotoGroup" :level="3">
    <fieldset class="mb-0" @disabled($privatePhotoWhyOff !== null)>
        <legend class="visually-hidden">Private photo</legend>
        @if ($privatePhotoWhyOff !== null)
            <div class="form-hint mb-3" data-testid="privatePhotoGroupNoPermission">{{ $privatePhotoWhyOff }}</div>
        @endif
        <x-field :id="'details-'.PersonPhotoInput::PRIVATE_PHOTO_FIELD" :field="PersonPhotoInput::PRIVATE_PHOTO_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::PersonPhoto" camera="environment" camera-testid="privatePhotoGroupCamera" hint="A PNG, JPEG, GIF or WebP picture."
                 :error="$faults->fieldFor(CreatePerson::FORM, PersonPhotoInput::PRIVATE_PHOTO_FIELD)" />
    </fieldset>
</x-card>
<x-card title="What happens next" id="whatHappensNextTitle" testid="whatHappensNext" :level="3">
    <p class="mb-0" data-testid="whatHappensNextOpens">{{ CreatePerson::NEXT_OPENS }}</p>
</x-card>
