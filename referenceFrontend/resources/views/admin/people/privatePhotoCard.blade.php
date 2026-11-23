{{--
    The Private photo card of a person's page (MEM-13, MEM-18), in its side column, under Details. It is
    drawn where the caller may read people ($photo is not null): the picture, a data: address the page's
    policy allows, at most 12rem wide; or, with none, "No private photo"; or the read's refusal. It has no
    press of its own: the private photo is set in the person's Edit (admin.people.editDetails). The card is
    the part personPrivatePhoto, drawn empty and hidden where there is no card, and Edit's save redraws it
    (ShowPerson::DETAILS).
--}}
@use('App\Support\Api\ShownRefusal')
@if ($photo !== null)
    <section id="personPrivatePhoto" data-mh-part class="card" aria-labelledby="privatePhotoTitle" data-testid="privatePhoto">
        <div class="card-header">
            <h2 class="card-title" id="privatePhotoTitle">Private photo</h2>
        </div>
        @if ($photo instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$photo" /></div>
        @elseif (is_string($photo))
            <div class="card-body">
                <img class="mh-private-photo" src="{{ $photo }}" alt="Private photo of {{ $person->displayName }}" data-testid="privatePhotoPicture">
            </div>
        @else
            <x-empty icon="user" testid="noPrivatePhoto">No private photo</x-empty>
        @endif
    </section>
@else
    <div id="personPrivatePhoto" data-mh-part hidden></div>
@endif
