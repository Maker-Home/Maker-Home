{{--
    The Orientation photo card of a person's page (MEM-13, MEM-18), in its side column, under Details. It is
    drawn where the caller may read people ($photo is not null): the picture, a data: address the page's
    policy allows, at most 12rem wide, with Replace; or, with none, "No orientation photo" with Add a photo;
    or the read's refusal. Replace and Add a photo open the one form that keeps the photo, in a modal, where
    the caller may set it ($maySet); for a caller who may not, each is drawn disabled and says so in a few
    words. Nothing removes the photo, so no Remove is drawn.
--}}
@use('App\Http\Controllers\Admin\People\ShowOrientationPhotoForm')
@use('App\Support\Api\ShownRefusal')
@if ($photo !== null)
    <section class="card" aria-labelledby="orientationPhotoTitle" data-testid="orientationPhoto">
        <div class="card-header">
            <h2 class="card-title" id="orientationPhotoTitle">Orientation photo</h2>
            @if (is_string($photo))
                <div class="card-actions">
                    @if ($maySet)
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.orientationPhoto.edit', ['personId' => $person->id]) }}" data-mh-modal data-testid="replaceOrientationPhoto">Replace</a>
                    @else
                        <button type="button" class="btn btn-outline-secondary btn-sm" disabled title="{{ ShowOrientationPhotoForm::NO_PERMISSION }}" data-testid="replaceOrientationPhoto">Replace<span class="visually-hidden">, {{ ShowOrientationPhotoForm::NO_PERMISSION }}</span></button>
                    @endif
                </div>
            @endif
        </div>
        @if ($photo instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$photo" /></div>
        @elseif (is_string($photo))
            <div class="card-body">
                <img class="mh-orientation-photo" src="{{ $photo }}" alt="Orientation photo of {{ $person->name }}" data-testid="orientationPicture">
            </div>
        @else
            <x-empty icon="user" testid="noOrientationPhoto">
                No orientation photo
                <x-slot:action>
                    @if ($maySet)
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.orientationPhoto.edit', ['personId' => $person->id]) }}" data-mh-modal data-testid="addOrientationPhoto">Add a photo</a>
                    @else
                        <button type="button" class="btn btn-outline-secondary btn-sm" disabled title="{{ ShowOrientationPhotoForm::NO_PERMISSION }}" data-testid="addOrientationPhoto">Add a photo<span class="visually-hidden">, {{ ShowOrientationPhotoForm::NO_PERMISSION }}</span></button>
                    @endif
                </x-slot:action>
            </x-empty>
        @endif
    </section>
@endif
