{{--
    The private photo, step 3 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowPrivatePhoto,
    MEM-22, MEM-13, MEM-18), a form's own page (<x-modal-page>, sent as a file) that the person's page opens
    in the modal, made for a phone: the kit's one photo field (<x-photo-field>), which takes the picture
    with the camera facing away from the person holding the phone (public/assets/camera.js, which this
    page and the person's page load) or chooses a file, and Save. $back is the person's page and $action
    the address the photo is sent to. A refusal comes back here in the API's words. Above the field, a
    line for whoever onboards to say to the member first: this is the photo the organization keeps of
    them, which admins and their instructors see, and not the profile photo that other people see.
    It carries $etag, the version tag of the person it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Onboarding\SetPrivatePhoto')
@php
    $photoFault = $faults->fieldFor(SetPrivatePhoto::FORM, SetPrivatePhoto::FILE_FIELD);
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="privatePhoto" testid="privatePhotoForm" save="Save" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(SetPrivatePhoto::FORM)" :etag="$etag">
        <p class="mb-3" data-testid="privatePhotoPrivate">Tell the member before you take it: this is their private photo, not their public one. Only admins and their instructors see it.</p>
        <x-photo-field id="privatePhoto-file" :name="SetPrivatePhoto::FILE_FIELD" label="Private photo" testid="privatePhotoCamera" camera="environment" required
                       :invalid="$faults->refusalFor(SetPrivatePhoto::FORM) !== null" :error="$photoFault" />
    </x-modal-page>
</x-layouts.portal>
