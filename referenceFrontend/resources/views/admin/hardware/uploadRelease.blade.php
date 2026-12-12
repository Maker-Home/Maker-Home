{{--
    The form that uploads a release (App\Http\Controllers\Admin\Hardware\ShowUploadHardwareRelease, HW-15):
    Type, offering only the types that take releases, the program's file and its version, sent as multipart
    form data. A form's own page (<x-modal-page>), which Add release in the head of the Hardware page's card
    Releases opens in a modal; its upload redraws that card, the list and the head of the page, and a
    refusal draws it again here, its fields marked, with the type and the version put back and the file to
    choose again. Its fields are drawn inside a disabled fieldset, and Upload disabled with
    ListHardware::MANAGE_NOT_GRANTED, for a person who may not upload ($mayUpload).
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
    <x-modal-page operation="uploadHardwareRelease" :title="ShowUploadHardwareRelease::TITLE" id="uploadRelease" testid="uploadRelease" save="Upload" files
                  :back="route('admin.hardware.index')" :action="route('admin.hardware.upload')" :refusal="$uploadRefused"
                  :saveDisabled="$mayUpload ? null : ListHardware::MANAGE_NOT_GRANTED">
        <x-slot:line>A corrected program takes a new version. You may be asked to confirm it is you.</x-slot:line>
        <fieldset {{ $mayUpload ? '' : 'disabled' }}>
            <x-field :field="UploadHardwareRelease::TYPE_FIELD" id="releaseType" label="Type" type="select" :error="$uploadRefused?->fields[UploadHardwareRelease::TYPE_FIELD] ?? null" testid="releaseType">
                @foreach (HardwareWords::releaseTypes() as $type)
                    <option value="{{ $type->value }}" @selected($chosenType === $type->value)>{{ HardwareWords::type($type) }}</option>
                @endforeach
            </x-field>
            <x-field :field="UploadHardwareRelease::FILE_FIELD" id="releaseFile" label="File" type="file" required :error="$uploadRefused?->fields[UploadHardwareRelease::FILE_FIELD] ?? null" testid="releaseFile" />
            <x-field :field="UploadHardwareRelease::VERSION_FIELD" id="releaseVersion" label="Version" width="short" :value="$uploadRefused !== null ? old(UploadHardwareRelease::VERSION_FIELD, '') : ''" placeholder="0.4.0" maxlength="32" required autocomplete="off" :error="$uploadRefused?->fields[UploadHardwareRelease::VERSION_FIELD] ?? null" testid="releaseVersion" />
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
