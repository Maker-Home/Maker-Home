{{--
    The box that revokes a set-up piece's key, a form's own page a piece's page opens in a modal: Revoke
    $name's key, carrying $etag, the key's version tag as it was read (HW-6, API-22).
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
