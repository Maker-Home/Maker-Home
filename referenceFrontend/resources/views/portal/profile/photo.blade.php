{{--
    The form that adds or replaces the person's photo (App\Http\Controllers\Portal\Profile\ShowPhotoForm):
    a form's own page (<x-modal-page>, sent as a file), which the profile opens in a modal over itself.
    One field that chooses a picture and one button. A refusal comes back here in the API's words.

    The field is the kit's one photo field (<x-photo-field>, docs/design.md MEM-13, D296): a file chosen,
    or a picture taken with the device's camera by public/assets/camera.js, which this page and the
    profile load.
    It carries $etag, the version tag of the record it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Profile\SetPhoto')
@use('App\Http\Controllers\Portal\Profile\ShowPhotoForm')
@php
    $fault = $faults->refusalFor(SetPhoto::FORM);
@endphp
<x-layouts.portal :title="ShowPhotoForm::TITLE" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowPhotoForm::TITLE" id="photo" testid="photoForm" save="Save the photo" method="put" files
                  :back="$back" :action="$action" :refusal="$fault" :etag="$etag"
                  line="It replaces the photo you have. Others see it on the page of a class you teach.">
        <x-photo-field id="photo-file" :name="SetPhoto::FILE_FIELD" label="Picture" testid="photoCamera" :invalid="$fault !== null" />
    </x-modal-page>
</x-layouts.portal>
