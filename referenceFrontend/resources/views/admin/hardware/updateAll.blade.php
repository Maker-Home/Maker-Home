{{--
    Update all, the form that orders a release onto every piece it fits
    (App\Http\Controllers\Admin\Hardware\ShowUpdateAllHardware, HW-15): "Update all readers", and one
    choice, Version, of $releases, each a release some piece states it runs, the highest version first and
    chosen. It carries, for each of $pieces, the pieces Update all may order as one read of the list gave
    them, its version tag (App\Support\Admin\RecordTags, under its id) and the version it states, which
    its order is held to. It says which pieces are ordered: those seen in the last $hours hours, but one that runs a
    higher version, which goes back on its own Update. What came of an order refused, and where none was
    ordered, is drawn in the form, which stays open. Ordering asks a recent reauthentication. It is a form's
    own page (<x-modal-page>): the Hardware page opens it in a modal.
--}}
@use('App\Http\Controllers\Admin\Hardware\UpdateAllHardware')
@use('App\Http\Controllers\Admin\Hardware\UpdateHardware')
@use('App\Support\Admin\HardwareWords')
@php
    $refused = $faults->refusalFor(UpdateAllHardware::FORM);
    $chosen = $refused !== null ? (string) old(UpdateHardware::RELEASE_FIELD, '') : '';
@endphp
<x-layouts.admin title="Update all readers" width="reading">
    <x-modal-page title="Update all readers" id="updateAll" testid="updateAllForm" save="Update"
                  :back="route('admin.hardware.index')" :action="route('admin.hardware.orderAll')" :refusal="$refused">
        @foreach ($pieces as $piece)
            <x-record-tag :of="$piece->id" :etag="\App\Support\Admin\RecordTags::forForm(request(), UpdateAllHardware::FORM, $piece->etag, $piece->id)" />
            @if ($piece->software?->version !== null)
                <input type="hidden" name="{{ UpdateHardware::STATED_FIELD }}[{{ $piece->id }}]" value="{{ $piece->software->version }}">
            @endif
        @endforeach
        <x-slot:line>Each one seen in the last {{ $hours }} hours is updated. One that runs a higher version is left out: update it on its own row to go back. You may be asked to confirm it is you.</x-slot:line>
        @if ($releases === [])
            <p class="mb-0" data-testid="noReleaseInstalled">No reader runs a release on file yet. Update one reader first.</p>
        @else
            <div class="mb-3">
                <label class="form-label" for="updateAllVersion">Version</label>
                <select @class(['form-select', 'is-invalid' => $refused?->concerns(UpdateHardware::RELEASE_FIELD)]) id="updateAllVersion" name="{{ UpdateHardware::RELEASE_FIELD }}" data-testid="updateAllVersion">
                    @foreach ($releases as $release)
                        <option value="{{ $release->id }}" @selected($chosen === '' ? $loop->first : $chosen === $release->id)>{{ $release->version }}{{ count(HardwareWords::releaseTypes()) > 1 ? ' ('.HardwareWords::type($release->type).')' : '' }}</option>
                    @endforeach
                </select>
                <x-admin.field-error :field="UpdateHardware::RELEASE_FIELD" id="updateAllVersionError" />
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
