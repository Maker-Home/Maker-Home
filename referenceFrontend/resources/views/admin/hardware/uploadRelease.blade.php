{{--
    The form that uploads a release (App\Http\Controllers\Admin\Hardware\ShowUploadHardwareRelease, HW-15):
    Type, offering only the types that take releases, the program's file and its version, sent as multipart
    form data. A form's own page (<x-modal-page>), which Add release in the head of the Hardware page's card
    Releases opens in a modal; its upload redraws that card, the list and the head of the page, and a
    refusal draws it again here, its fields marked, with the type and the version put back and the file to
    choose again. Its fields are drawn inside a disabled fieldset, and Upload disabled with
    ListHardware::MANAGE_NOT_HELD, for a person who may not upload ($mayUpload).
--}}
@use('App\Http\Controllers\Admin\Hardware\ListHardware')
@use('App\Http\Controllers\Admin\Hardware\ShowUploadHardwareRelease')
@use('App\Http\Controllers\Admin\Hardware\UploadHardwareRelease')
@use('App\Support\Admin\HardwareWords')
@php
    $uploadRefused = $faults->refusalFor(UploadHardwareRelease::FORM);
    $chosenType = $uploadRefused !== null ? (string) old(UploadHardwareRelease::TYPE_FIELD, '') : '';
@endphp
<x-layouts.admin :title="ShowUploadHardwareRelease::TITLE" width="reading">
    <x-modal-page :title="ShowUploadHardwareRelease::TITLE" id="uploadRelease" testid="uploadRelease" save="Upload" files
                  :back="route('admin.hardware.index')" :action="route('admin.hardware.upload')" :refusal="$uploadRefused"
                  :saveDisabled="$mayUpload ? null : ListHardware::MANAGE_NOT_HELD">
        <x-slot:line>A corrected program takes a new version. You may be asked to confirm it is you.</x-slot:line>
        <fieldset {{ $mayUpload ? '' : 'disabled' }}>
            <div class="mb-3">
                <label class="form-label" for="releaseType">Type</label>
                <select @class(['form-select', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::TYPE_FIELD)]) id="releaseType" name="{{ UploadHardwareRelease::TYPE_FIELD }}" data-testid="releaseType">
                    @foreach (HardwareWords::releaseTypes() as $type)
                        <option value="{{ $type->value }}" @selected($chosenType === $type->value)>{{ HardwareWords::type($type) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label" for="releaseFile">File</label>
                <input type="file" @class(['form-control', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::FILE_FIELD)]) id="releaseFile" name="{{ UploadHardwareRelease::FILE_FIELD }}" required data-testid="releaseFile">
            </div>
            <div class="mb-3">
                <label class="form-label" for="releaseVersion">Version</label>
                <input type="text" @class(['form-control', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::VERSION_FIELD)]) id="releaseVersion" name="{{ UploadHardwareRelease::VERSION_FIELD }}" value="{{ $uploadRefused !== null ? old(UploadHardwareRelease::VERSION_FIELD, '') : '' }}" placeholder="0.4.0" maxlength="32" required autocomplete="off" data-testid="releaseVersion">
            </div>
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
