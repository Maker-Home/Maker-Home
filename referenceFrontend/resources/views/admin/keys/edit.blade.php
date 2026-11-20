{{--
    The form that changes a working key's name and how long it may go unused before a warning
    (App\Http\Controllers\Admin\Keys\ShowChangeIntegrationKey). It is a form's own page (<x-modal-page>):
    the key's page opens it in a modal, and it is a page of its own with script off. A key's permissions,
    its end and its app are fixed when it is made, so they are not here. It carries $etag, the version tag
    of the key it was drawn with (App\Support\Admin\RecordTags).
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
    </x-modal-page>
</x-layouts.admin>
