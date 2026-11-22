{{--
    The form that changes a working key's name and how long it may go unused before a warning
    (App\Http\Controllers\Admin\Keys\ShowChangeIntegrationKey). It is a form's own page (<x-modal-page>):
    the key's page opens it in a modal, and it is a page of its own with script off. A key's permissions,
    its end and its app are fixed when it is made, so they are not here. It carries $etag, the version tag
    of the key it was drawn with (App\Support\Admin\RecordTags).

    Allowed networks (admin.keys.networks) is drawn as the key holds them, or as the form sent them where
    it is drawn again after a refusal, and disabled, with the kit's sentence, where $mayManage says the
    person may not manage keys. The networks the key held as the form was drawn travel with it, in
    hidden fields ($drawn), so that a save that leaves them as they were changes nothing of them.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin title="Edit the key" width="reading">
    <x-modal-page title="Edit the key" id="changeKey" testid="changeKeyForm" save="Save the key" method="patch"
                  :back="route('admin.keys.show', ['integrationKeyId' => $key->id])"
                  :action="route('admin.keys.change', ['integrationKeyId' => $key->id])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>Permissions cannot be changed: for other permissions, create a new key.</x-slot:line>
        <div class="mb-3">
            <label class="form-label required" for="keyName">Name</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="keyName" name="name" value="{{ old('name', $key->name) }}" required maxlength="100" aria-describedby="keyNameError">
            <x-admin.field-error field="name" id="keyNameError" />
        </div>
        @include('admin.keys.every', ['every' => old('heartbeatIntervalSeconds', $key->heartbeatIntervalSeconds ?? ''), 'refused' => $refused])
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Keys\ChangeIntegrationKey::DRAWN_BUILDING }}" value="{{ $drawn->buildingNetwork ? '1' : '0' }}">
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Keys\ChangeIntegrationKey::DRAWN_RANGES }}" value="{{ $drawn->lines() }}">
        @include('admin.keys.networks', ['networks' => \App\Support\Admin\KeyNetworks::drawn(request(), $drawn), 'refused' => $refused, 'field' => 'ranges', 'disabled' => ! $mayManage])
    </x-modal-page>
</x-layouts.admin>
