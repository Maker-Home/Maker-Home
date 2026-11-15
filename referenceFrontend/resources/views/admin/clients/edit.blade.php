{{--
    The form that changes a client's name and return addresses
    (App\Http\Controllers\Admin\Clients\ShowChangeClient). It is a form's own page (<x-modal-page>): the
    client's page opens it in a modal, and it is a page of its own with script off. For this site's own
    client ($ownClient) it names the return addresses this site uses ($ownAddresses), which must stay.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin title="Change the app" width="reading">
    <x-modal-page title="Change the app" id="changeClient" testid="clientForm" save="Save the app" method="patch"
                  :back="route('admin.clients.show', ['clientId' => $client->id])"
                  :action="route('admin.clients.change', ['clientId' => $client->id])"
                  :refusal="$refused">
        <x-slot:line>{{ $client->name }}. You may be asked to confirm it is you.</x-slot:line>
        @if ($ownClient)
            <div class="alert alert-warning" role="note" data-testid="ownClientAddresses">
                <p>This is the site you are using now. Keep these return addresses, or nobody can sign in here, you included:</p>
                <ul class="mb-0">
                    @foreach ($ownAddresses as $address)
                        <li><code>{{ $address }}</code></li>
                    @endforeach
                </ul>
            </div>
        @endif
        @include('admin.clients.form', ['client' => $client, 'refused' => $refused])
    </x-modal-page>
</x-layouts.admin>
