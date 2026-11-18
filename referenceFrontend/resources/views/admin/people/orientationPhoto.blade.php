{{--
    Adding or replacing a person's orientation photo (App\Http\Controllers\Admin\People\ShowOrientationPhotoForm,
    MEM-13, MEM-18): one field that chooses a picture, or takes one with the device's camera where it has
    one (`capture`, which needs no script), and Save. $back is the person's page and $action the address
    the photo is sent to. A refusal comes back here in the API's words. It is a form's own page
    (<x-modal-page>, sent as a file), which the person's page opens in a modal.
--}}
@use('App\Http\Controllers\Admin\People\SetOrientationPhoto')
@use('App\Http\Controllers\Admin\People\ShowOrientationPhotoForm')
@php
    $photoFault = $faults->fieldFor(SetOrientationPhoto::FORM, SetOrientationPhoto::FILE_FIELD);
@endphp
<x-layouts.admin :title="ShowOrientationPhotoForm::TITLE">
    <x-modal-page :title="ShowOrientationPhotoForm::TITLE" id="orientationPhoto" testid="orientationPhotoForm" save="Save" method="put" files
                  :back="$back" :action="$action" :refusal="$faults->refusalFor(SetOrientationPhoto::FORM)">
        <div class="mb-0">
            <label class="form-label required" for="orientationPhoto-file">Photo</label>
            <input type="file" @class(['form-control', 'is-invalid' => $photoFault !== null]) id="orientationPhoto-file" name="{{ SetOrientationPhoto::FILE_FIELD }}" required
                   accept="image/*" capture="environment" aria-describedby="orientationPhoto-file-hint{{ $photoFault !== null ? ' orientationPhoto-file-error' : '' }}" @if ($photoFault !== null) aria-invalid="true" @endif>
            <div class="form-hint" id="orientationPhoto-file-hint">A PNG, JPEG, GIF or WebP picture.</div>
            @if ($photoFault !== null)
                <div class="invalid-feedback" id="orientationPhoto-file-error">{{ $photoFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-layouts.admin>
