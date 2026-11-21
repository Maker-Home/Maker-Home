{{--
    The form that sets what a piece of hardware reads (App\Http\Controllers\Admin\Hardware\ShowSetCredentialTypes,
    ACC-24): $piece as the API reads it, and a tick for each type of credential, with $reads, the types it
    reads now, ticked; after a refusal, those that were sent. Setting it asks a recent reauthentication, so
    the person may be asked to confirm it is them. It carries the piece's version tag as it was read (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): the Hardware
    page opens it in a modal.
--}}
@use('App\Http\Controllers\Admin\Hardware\SetCredentialTypes')
@php
    $refused = $faults->refusalFor(SetCredentialTypes::FORM);
    $sent = old(SetCredentialTypes::FIELD);
    $ticked = $faults->form === SetCredentialTypes::FORM ? (is_array($sent) ? array_values(array_filter($sent, is_string(...))) : []) : $reads;
@endphp
<x-layouts.admin title="Reads" width="reading">
    <x-modal-page :title="'What '.$piece->name.' reads'" id="credentialTypes" testid="credentialTypesForm" save="Save" method="put"
                  :back="route('admin.hardware.index')" :action="route('admin.hardware.setCredentialTypes', ['hardwareId' => $piece->id])"
                  :refusal="$refused" :etag="\App\Support\Admin\RecordTags::forForm(request(), SetCredentialTypes::FORM, $piece->etag)">
        <x-slot:line>You may be asked to confirm it is you.</x-slot:line>
        @include('admin.hardware.credentialTypeTicks', ['ticked' => $ticked, 'refused' => $refused, 'idPrefix' => 'credentialTypes'])
    </x-modal-page>
</x-layouts.admin>
