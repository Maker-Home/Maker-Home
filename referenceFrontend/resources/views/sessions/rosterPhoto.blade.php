{{--
    One person's photo on a roster, drawn large (App\Services\Sessions\RosterPhoto, POR-12, MEM-13), in the layout of
    the roster it was opened from ($layout): a record to read (<x-modal-page>, read-only) titled with the person's
    name ($title), holding the photo ($photo, the address the row draws it from) at the picture's own width, never
    wider than the dialog, centered, with "Photo of {name}" to a screen reader, and Close back to the roster ($back).
    A tap on the photo of the person's row opens it in the modal; with script off it is a page of its own. Where
    the roster could not be read ($refused) the server's words stand in the photo's place.
--}}
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only id="rosterPhoto" testid="rosterPhoto">
        @if ($refused !== null)
            <div data-testid="rosterPhotoRefused"><x-refusal :refusal="$refused" /></div>
        @else
            <img class="mh-roster-photo" src="{{ $photo }}" alt="Photo of {{ $title }}" data-testid="rosterPhotoLarge">
        @endif
    </x-modal-page>
</x-dynamic-component>
