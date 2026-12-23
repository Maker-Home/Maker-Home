{{--
    The form Install all updates, which orders a release onto every piece it fits: one choice of $releases,
    each a release some piece states it runs, the highest first and chosen, carrying for each of $pieces its
    version tag and the version it states (HW-15). It says which pieces are ordered, those seen in the last
    $hours hours but one that runs a higher version, and what came of an order refused is drawn in the form,
    which stays open.
--}}
@use('App\Http\Controllers\Admin\Hardware\UpdateAllHardware')
@use('App\Http\Controllers\Admin\Hardware\UpdateHardware')
@use('App\Support\Admin\HardwareWords')
@php
    $refused = $faults->refusalFor(UpdateAllHardware::FORM);
    $chosen = $refused !== null ? (string) old(UpdateHardware::RELEASE_FIELD, '') : '';
@endphp
<x-layouts.admin title="Install updates on all readers" width="reading">
    <x-modal-page operation="installHardwareRelease" title="Install updates on all readers" id="updateAll" testid="updateAllForm" save="Install"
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
            <x-field id="updateAllVersion" :field="UpdateHardware::RELEASE_FIELD" label="Version" type="select" width="medium" testid="updateAllVersion" :error="$refused?->fields[UpdateHardware::RELEASE_FIELD] ?? null">
                @foreach ($releases as $release)
                    <option value="{{ $release->id }}" @selected($chosen === '' ? $loop->first : $chosen === $release->id)>{{ $release->version }}{{ count(HardwareWords::releaseTypes()) > 1 ? ' ('.HardwareWords::type($release->type).')' : '' }}</option>
                @endforeach
            </x-field>
        @endif
    </x-modal-page>
</x-layouts.admin>
