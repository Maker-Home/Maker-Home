{{--
    A key just made or replaced (App\Http\Controllers\Admin\Keys\MakeIntegrationKey and
    ReplaceIntegrationKey): its value, shown on this page and on no other. Nothing keeps it.
--}}
<x-layouts.admin :title="$heading">
    <div class="page-header d-print-none">
        <h1 class="page-title">{{ $heading }}</h1>
    </div>
    <section class="card" aria-labelledby="secretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="secretTitle">{{ $made->integrationKey->name }}</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">Copy the key now. It is shown this once and never again.</div>
            <label class="form-label" for="shownKey">The key</label>
            <input type="text" class="form-control font-monospace" id="shownKey" value="{{ $made->key }}" readonly autocomplete="off" spellcheck="false">
            <p class="mt-3 mb-0"><a href="{{ route('admin.keys.show', ['integrationKeyId' => $made->integrationKey->id]) }}">Go to the key</a></p>
        </div>
    </section>
</x-layouts.admin>
