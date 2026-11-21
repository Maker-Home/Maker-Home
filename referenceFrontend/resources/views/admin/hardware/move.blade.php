{{--
    The form that moves a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowMoveHardware, HW-5):
    $piece as the API reads it, and one choice of where it is, of nowhere and the $places, each area drawn
    under the one it is inside with its tools beneath it, with where it is now chosen. Its key is not changed. Moving asks a recent reauthentication, so the person may be asked to confirm it is
    them. It carries the piece's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the Hardware page opens it in a modal.
--}}
@use('App\Http\Controllers\Admin\Hardware\MoveHardware')
@use('App\Support\Admin\LocationChoice')
@php
    $refused = $faults->refusalFor(MoveHardware::FORM);
    $chosen = (string) ($faults->form === MoveHardware::FORM ? old('location', '') : ($piece->location === null ? '' : LocationChoice::value($piece->location->type, $piece->location->id)));
@endphp
<x-layouts.admin title="Move hardware" width="reading">
    <x-modal-page :title="'Move '.$piece->name" id="move" testid="moveHardwareForm" save="Move it" method="put"
                  :back="route('admin.hardware.index')" :action="route('admin.hardware.locate', ['hardwareId' => $piece->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), MoveHardware::FORM, $piece->etag)">
        <x-slot:line>What it opens follows where it is. Its key does not change. You may be asked to confirm it is you.</x-slot:line>
        <div class="mb-3">
            <label class="form-label" for="moveLocation">Location</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('id')]) id="moveLocation" name="location">
                @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $chosen])
            </select>
            <x-admin.field-error field="id" id="moveLocationError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
