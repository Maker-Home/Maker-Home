{{--
    The box that revokes a set-up piece's key (App\Http\Controllers\Admin\Hardware\ShowRevokeHardwareKey,
    docs/design.md HW-4, API-22): "Revoke" $name's key, where $name is the piece's name as the key's answer
    names it, and what follows. It carries $etag, the version tag of the key as it was read
    (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): a piece's page opens it in
    a modal, whose save redraws that page's head and form in place, and it is a page of its own with script off.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin title="Revoke the key" width="reading">
    <x-modal-page operation="revokeIntegrationKey" :title="'Revoke '.$name.'\'s key?'" id="revokeHardwareKey" testid="revokeHardwareKeyForm" save="Revoke" method="delete"
                  :back="route('admin.hardware.show', ['hardwareId' => $hardwareId, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.hardware.revokeKeyNow', ['hardwareId' => $hardwareId, 'integrationKeyId' => $key->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :refusal="$refused" :etag="$etag">
        <x-slot:line>It stops working at once.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <p class="mb-0">Set it up again to bring it back. You may be asked to confirm it is you.</p>
    </x-modal-page>
</x-layouts.admin>
