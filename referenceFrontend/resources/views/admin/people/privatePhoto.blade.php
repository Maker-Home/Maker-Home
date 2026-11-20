{{--
    Adding or replacing a person's private photo (App\Http\Controllers\Admin\People\ShowPrivatePhotoForm,
    MEM-13, MEM-18): the kit's one photo field (<x-photo-field>), which chooses a file or takes the picture
    then with the device's camera (public/assets/camera.js, which this page and the person's page load),
    and Save. $back is the person's page and $action the address the photo is sent to. A refusal comes back here in the API's words. It is a form's own page
    (<x-modal-page>, sent as a file), which the person's page opens in a modal.
    It carries $etag, the version tag of the person it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\People\SetPrivatePhoto')
@use('App\Http\Controllers\Admin\People\ShowPrivatePhotoForm')
@php
    $photoFault = $faults->fieldFor(SetPrivatePhoto::FORM, SetPrivatePhoto::FILE_FIELD);
@endphp
<x-layouts.admin :title="ShowPrivatePhotoForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowPrivatePhotoForm::TITLE" id="privatePhoto" testid="privatePhotoForm" save="Save" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(SetPrivatePhoto::FORM)" :etag="$etag">
        <x-photo-field id="privatePhoto-file" :name="SetPrivatePhoto::FILE_FIELD" label="Private photo" testid="privatePhotoCamera" camera="environment" required
                       :invalid="$faults->refusalFor(SetPrivatePhoto::FORM) !== null" :error="$photoFault" />
    </x-modal-page>
</x-layouts.admin>
