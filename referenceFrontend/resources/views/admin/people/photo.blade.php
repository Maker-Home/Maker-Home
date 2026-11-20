{{--
    Adding or changing a person's photo (App\Http\Controllers\Admin\People\ShowPersonPhotoForm, MEM-13):
    the kit's one photo field (<x-photo-field>), which chooses a file or takes the picture then with the
    device's camera (public/assets/camera.js, which this page and the person's page load), and Save the
    photo. $back is the person's page and $action the address the photo is sent to. A refusal comes back
    here in the API's words: a file the API refused is said beside the field, any other refusal above it.
    It is a form's own page (<x-modal-page>, sent as a file), which the person's page opens in a modal.
    It carries $etag, the version tag of the person it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\People\SetPersonPhoto')
@use('App\Http\Controllers\Admin\People\ShowPersonPhotoForm')
@php
    $refusal = $faults->refusalFor(SetPersonPhoto::FORM);
    $fileRefused = $refusal !== null && $refusal->code === RefusalCode::FileRefused->value;
    $photoFault = $faults->fieldFor(SetPersonPhoto::FORM, SetPersonPhoto::FILE_FIELD) ?? ($fileRefused ? $refusal->message : null);
@endphp
<x-layouts.admin :title="ShowPersonPhotoForm::TITLE">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="ShowPersonPhotoForm::TITLE" id="personPhoto" testid="personPhotoForm" save="Save the photo" method="put" files
                  :back="$back" :action="$action" :refusal="$fileRefused ? null : $refusal" :etag="$etag">
        <x-photo-field id="personPhoto-file" :name="SetPersonPhoto::FILE_FIELD" label="Photo" testid="personPhotoCamera" camera="environment" required
                       :invalid="$refusal !== null" :error="$photoFault" />
    </x-modal-page>
</x-layouts.admin>
