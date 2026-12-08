{{--
    A picture of the gallery Pictures from classes on a course's page (docs/design.md POR-8, EVT-47), its own
    page, which the gallery's thumbnail opens in the kit's modal and, with script off, as a page: the picture at
    its width, at most the column's ($picture), the class it was taken at by its name and day ($caption), and
    Close back to the course's page ($back). In the public layout for a visitor, drawn at the public address
    ($public), and in the portal's for a person signed in ($layout).
--}}
<x-dynamic-component :component="'layouts.'.$layout" :title="$title" width="reading">
    <x-modal-page :title="$title" :back="$back" read-only testid="coursePicture" id="coursePicture">
        <x-picture class="mh-gallery__large" :picture="$picture" :public="$public" :alt="$caption" testid="coursePictureLarge" />
        <p class="text-secondary mb-0" data-testid="coursePictureCaption">{{ $caption }}</p>
    </x-modal-page>
</x-dynamic-component>
