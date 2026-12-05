{{--
    The side of a new person's page (admin.people.detailsSection with no person, ADM-2): the Photo card, the
    kit's one photo field (<x-photo-field>, with public/assets/camera.js, which the page loads), whose picture
    is sent after the person is made as the person's page sends it (setPersonPhoto, App\Http\Controllers\Admin\People\CreatePerson),
    drawn disabled with the kit's sentence where the caller may not set it ($photoWhyOff); and What happens
    next, the two lines on what Create leads to.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
@use('App\Http\Controllers\Admin\People\PersonPhotoInput')
<x-card title="Photo" id="photoGroupTitle" testid="photoGroup" :level="3">
    <fieldset class="mb-0" @disabled($photoWhyOff !== null)>
        <legend class="visually-hidden">Photo</legend>
        @if ($photoWhyOff !== null)
            <div class="form-hint mb-3" data-testid="photoGroupNoPermission">{{ $photoWhyOff }}</div>
        @endif
        <x-photo-field :id="'details-'.PersonPhotoInput::PHOTO_FIELD" :name="PersonPhotoInput::PHOTO_FIELD" label="Picture" testid="photoGroupCamera" camera="environment"
                       :error="$faults->fieldFor(CreatePerson::FORM, PersonPhotoInput::PHOTO_FIELD)" />
    </fieldset>
</x-card>
<x-card title="What happens next" id="whatHappensNextTitle" testid="whatHappensNext" :level="3">
    <p data-testid="whatHappensNextOpens">{{ CreatePerson::NEXT_OPENS }}</p>
    <p class="mb-0" data-testid="newPersonLine">{{ CreatePerson::NEXT_SIGN_IN }}</p>
</x-card>
