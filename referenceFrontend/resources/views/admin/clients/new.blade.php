{{--
    The form that registers a client (App\Http\Controllers\Admin\Clients\ShowNewClient). It is a form's own
    page (<x-modal-page>): the list opens it in a modal, and it is a page of its own with script off. The
    client's secret is never shown here, nor in the modal: the form is marked shown once (`shownOnce`,
    data-mh-shown-once), so the browser sends it itself and the secret is shown on the whole page that
    answers it, or that answers the dialog that confirms it is you where the API asks for a recent one.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin title="Register an app" width="reading">
    <x-modal-page operation="registerClient" title="Register an app" id="newClient" testid="clientForm" save="Register the app" shown-once
                  :back="route('admin.clients.index')"
                  :action="route('admin.clients.register')"
                  :refusal="$refused">
        <x-slot:line>You may be asked to confirm it is you. Its secret is shown once, on the next page.</x-slot:line>
        @include('admin.clients.form', ['client' => null, 'refused' => $refused])
    </x-modal-page>
</x-layouts.admin>
