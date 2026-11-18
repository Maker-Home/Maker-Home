{{--
    Adding or replacing a person's orientation photo (App\Http\Controllers\Admin\People\ShowOrientationPhotoForm,
    MEM-13, MEM-18): the kit's one photo field (<x-photo-field>), which chooses a file or takes the picture
    then with the device's camera (public/assets/camera.js, which this page and the person's page load),
    and Save. $back is the person's page and $action the address the photo is sent to. A refusal comes back here in the API's words. It is a form's own page
    (<x-modal-page>, sent as a file), which the person's page opens in a modal.
--}}
@use('App\Http\Controllers\Admin\People\SetOrientationPhoto')
@use('App\Http\Controllers\Admin\People\ShowOrientationPhotoForm')
@php
    $photoFault = $faults->fieldFor(SetOrientationPhoto::FORM, SetOrientationPhoto::FILE_FIELD);
@endphp
<x-layouts.admin :title="ShowOrientationPhotoForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowOrientationPhotoForm::TITLE" id="orientationPhoto" testid="orientationPhotoForm" save="Save" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(SetOrientationPhoto::FORM)">
        <x-photo-field id="orientationPhoto-file" :name="SetOrientationPhoto::FILE_FIELD" label="Orientation photo" testid="orientationPhotoCamera" camera="environment" required
                       :invalid="$faults->refusalFor(SetOrientationPhoto::FORM) !== null" :error="$photoFault" />
    </x-modal-page>
</x-layouts.admin>
