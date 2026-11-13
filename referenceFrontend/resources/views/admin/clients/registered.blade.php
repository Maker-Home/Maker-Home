{{-- A client just registered (App\Http\Controllers\Admin\Clients\RegisterClient): its id and its secret, shown on this page and on no other. --}}
<x-layouts.admin title="The client was registered">
    <div class="page-header d-print-none">
        <h1 class="page-title">The client was registered</h1>
    </div>
    <section class="card" aria-labelledby="clientSecretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="clientSecretTitle">{{ $registered->client->name }}</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">Copy the secret now. It is shown this once and never again.</div>
            <div class="mb-3">
                <label class="form-label" for="shownClientId">Client id</label>
                <input type="text" class="form-control font-monospace" id="shownClientId" value="{{ $registered->client->id }}" readonly autocomplete="off" spellcheck="false">
            </div>
            <label class="form-label" for="shownSecret">Client secret</label>
            <input type="text" class="form-control font-monospace" id="shownSecret" value="{{ $registered->secret }}" readonly autocomplete="off" spellcheck="false">
            <p class="mt-3 mb-0"><a href="{{ route('admin.clients.show', ['clientId' => $registered->client->id]) }}">Go to the client</a></p>
        </div>
    </section>
</x-layouts.admin>
