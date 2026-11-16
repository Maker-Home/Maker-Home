{{--
    The form that moves a piece of hardware (App\Http\Controllers\Admin\Hardware\ShowMoveHardware, HW-5):
    $piece as the API reads it, and a choice of nowhere, the $tools and the $areas, with where it is now
    chosen. Its key is not changed. Moving asks a recent reauthentication, so the person may be asked to confirm it is
    them. It is a form's own page (<x-modal-page>): the Hardware page opens it in a modal.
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
                  :refusal="$refused">
        <x-slot:line>What it opens follows where it is. Its key does not change. You may be asked to confirm it is you.</x-slot:line>
        <div class="mb-3">
            <label class="form-label" for="moveLocation">Location</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('id')]) id="moveLocation" name="location">
                <option value="">None</option>
                @if ($tools !== [])
                    <optgroup label="Tools">
                        @foreach ($tools as $tool)
                            <option value="{{ LocationChoice::value($tool->type, $tool->id) }}" @selected($chosen === LocationChoice::value($tool->type, $tool->id))>{{ $tool->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($areas !== [])
                    <optgroup label="Areas">
                        @foreach ($areas as $area)
                            <option value="{{ LocationChoice::value($area->type, $area->id) }}" @selected($chosen === LocationChoice::value($area->type, $area->id))>{{ $area->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </select>
            <x-admin.field-error field="id" id="moveLocationError" />
        </div>
    </x-modal-page>
</x-layouts.admin>
