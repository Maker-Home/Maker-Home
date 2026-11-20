{{--
    The Private photo card of a person's page (MEM-13, MEM-18), in its side column, under Details. It is
    drawn where the caller may read people ($photo is not null): the picture, a data: address the page's
    policy allows, at most 12rem wide, with Replace; or, with none, "No private photo" with Add a photo;
    or the read's refusal. Replace and Add a photo open the one form that keeps the photo, in a modal, where
    the caller may set it ($maySet); for a caller who may not, each is drawn disabled and says so in a few
    words. Nothing removes the photo, so no Remove is drawn. The card is the part personPrivatePhoto,
    drawn empty and hidden where there is no card, and a save redraws it (ShowPerson::PHOTO).
--}}
@use('App\Support\Api\ShownRefusal')
@if ($photo !== null)
    <section id="personPrivatePhoto" data-mh-part class="card" aria-labelledby="privatePhotoTitle" data-testid="privatePhoto">
        <div class="card-header">
            <h2 class="card-title" id="privatePhotoTitle">Private photo</h2>
            @if (is_string($photo))
                <div class="card-actions">
                    <x-permitted-action :when="$maySet" label="Replace" testid="replacePrivatePhoto" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.privatePhoto.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::PHOTO }}" data-testid="replacePrivatePhoto">Replace</a></x-permitted-action>
                </div>
            @endif
        </div>
        @if ($photo instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$photo" /></div>
        @elseif (is_string($photo))
            <div class="card-body">
                <img class="mh-private-photo" src="{{ $photo }}" alt="Private photo of {{ $person->displayName }}" data-testid="orientationPicture">
            </div>
        @else
            <x-empty icon="user" testid="noPrivatePhoto">
                No private photo
                <x-slot:action>
                    <x-permitted-action :when="$maySet" label="Add a photo" testid="addPrivatePhoto" small><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.privatePhoto.edit', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPerson::PHOTO }}" data-testid="addPrivatePhoto">Add a photo</a></x-permitted-action>
                </x-slot:action>
            </x-empty>
        @endif
    </section>
@else
    <div id="personPrivatePhoto" data-mh-part hidden></div>
@endif
