{{--
    A client just registered (App\Http\Controllers\Admin\Clients\RegisterClient): its id and its secret,
    shown on this page and on no other. Nothing keeps the secret. This is always a whole page, the answer
    to the press that sent the form, and never a modal's page, so it cannot be opened again.
--}}
<x-layouts.admin title="The app was registered" width="reading">
    <x-page-header title="The app was registered">{{ $registered->client->name }}</x-page-header>
    <section class="card" aria-labelledby="clientSecretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="clientSecretTitle">Copy the secret now</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">It is shown this once and never again.</div>
            <div class="mb-3">
                <label class="form-label" for="shownClientId">App ID (client ID)</label>
                <input type="text" class="form-control font-monospace" id="shownClientId" value="{{ $registered->client->id }}" readonly autocomplete="off" spellcheck="false">
            </div>
            <label class="form-label" for="shownSecret">App secret (client secret)</label>
            <input type="text" class="form-control font-monospace" id="shownSecret" value="{{ $registered->secret }}" readonly autocomplete="off" spellcheck="false">
        </div>
        <div class="card-footer"><a class="btn btn-primary" href="{{ route('admin.clients.show', ['clientId' => $registered->client->id]) }}">Go to the app</a></div>
    </section>
</x-layouts.admin>
