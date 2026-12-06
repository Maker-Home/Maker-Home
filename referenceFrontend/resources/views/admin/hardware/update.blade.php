{{--
    Install update, the form that orders one piece to run a release (App\Http\Controllers\Admin\Hardware\ShowUpdateHardware,
    HW-15): "Install update on" and $piece's name, the version it states ($stated, null where it stated none), and one
    choice, Version, of $releases, the releases of its type with the highest version first and chosen, or
    the refusal of their read. A release lower than the version it states is marked as going back from
    it. It carries the piece's version tag as it was read (App\Support\Admin\RecordTags) and the version it
    showed, which the server holds the order to. Ordering asks a recent reauthentication. It is a form's own
    page (<x-modal-page>): a piece's page opens it in a modal.
--}}
@use('App\Http\Controllers\Admin\Hardware\UpdateHardware')
@use('App\Support\Admin\ReleaseVersions')
@use('App\Support\Api\ShownRefusal')
@php
    $refused = $faults->refusalFor(UpdateHardware::FORM);
    $chosen = $refused !== null ? (string) old(UpdateHardware::RELEASE_FIELD, '') : '';
@endphp
<x-layouts.admin title="Install update" width="reading">
    <x-modal-page operation="installHardwareRelease" :title="'Install update on '.$piece->name" id="update" testid="updateHardwareForm" save="Install" method="put"
                  :back="route('admin.hardware.show', ['hardwareId' => $piece->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :action="route('admin.hardware.order', ['hardwareId' => $piece->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), UpdateHardware::FORM, $piece->etag)">
        <x-slot:line>{{ $stated === null ? 'It has not said which version it runs.' : 'It runs '.$stated.' now.' }} You may be asked to confirm it is you.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        @if ($stated !== null)
            <input type="hidden" name="{{ UpdateHardware::STATED_FIELD }}" value="{{ $stated }}">
        @endif
        @if ($releases instanceof ShownRefusal)
            <x-refusal :refusal="$releases" />
        @elseif ($releases === [])
            <p class="mb-0" data-testid="noReleaseOfType">No release of its type is uploaded yet. Upload one under Releases.</p>
        @else
            <x-field id="updateVersion" :field="UpdateHardware::RELEASE_FIELD" label="Version" type="select" width="medium" testid="updateVersion" :error="$refused?->fields[UpdateHardware::RELEASE_FIELD] ?? null">
                @foreach ($releases as $release)
                    <option value="{{ $release->id }}" @selected($chosen === '' ? $loop->first : $chosen === $release->id)>{{ $release->version }}{{ ReleaseVersions::higher($stated, $release->version) ? ' (goes back from '.$stated.')' : (ReleaseVersions::same($stated, $release->version) ? ' (it runs this now)' : '') }}</option>
                @endforeach
            </x-field>
        @endif
    </x-modal-page>
</x-layouts.admin>
