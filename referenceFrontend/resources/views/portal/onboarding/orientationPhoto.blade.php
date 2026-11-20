{{--
    The orientation photo, step 3 of onboarding (App\Http\Controllers\Portal\Onboarding\ShowOrientationPhoto,
    MEM-22, MEM-13, MEM-18), a form's own page (<x-modal-page>, sent as a file) that the person's page opens
    in the modal, made for a phone: the kit's one photo field (<x-photo-field>), which takes the picture
    with the camera facing away from the person holding the phone (public/assets/camera.js, which this
    page and the person's page load) or chooses a file, and Save. $back is the person's page and $action
    the address the photo is sent to. A refusal comes back here in the API's words. Above the field, a
    line for whoever onboards to say to the member first: this is the photo the organization keeps of
    them, which admins and instructors see, and not the profile photo that other people see.
--}}
@use('App\Http\Controllers\Portal\Onboarding\SetOrientationPhoto')
@php
    $photoFault = $faults->fieldFor(SetOrientationPhoto::FORM, SetOrientationPhoto::FILE_FIELD);
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="orientationPhoto" testid="orientationPhotoForm" save="Save" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(SetOrientationPhoto::FORM)">
        <p class="mb-3" data-testid="orientationPhotoPrivate">Tell the member before you take it: this is their private photo, not their public one. Only admins and instructors see it.</p>
        <x-photo-field id="orientationPhoto-file" :name="SetOrientationPhoto::FILE_FIELD" label="Orientation photo" testid="orientationPhotoCamera" camera="environment" required
                       :invalid="$faults->refusalFor(SetOrientationPhoto::FORM) !== null" :error="$photoFault" />
    </x-modal-page>
</x-layouts.portal>
