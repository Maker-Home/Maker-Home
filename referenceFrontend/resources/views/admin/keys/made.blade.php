{{--
    A key just made or replaced (App\Http\Controllers\Admin\Keys\MakeIntegrationKey and
    ReplaceIntegrationKey): its value, shown on this page and on no other. Nothing keeps it. This is always
    a whole page, the answer to the press that sent the form, and never a modal's page: it holds no part a
    modal could take, so it cannot be opened again.
--}}
<x-layouts.admin :title="$heading" width="reading">
    <x-page-header :title="$heading">{{ $made->integrationKey->name }}</x-page-header>
    <section class="card" aria-labelledby="secretTitle" data-testid="shownOnce">
        <div class="card-header"><h2 class="card-title" id="secretTitle">Copy the key now</h2></div>
        <div class="card-body">
            <div class="alert alert-warning" role="status">It is shown this once and never again.</div>
            <label class="form-label" for="shownKey">The key</label>
            <input type="text" class="form-control font-monospace" id="shownKey" value="{{ $made->key }}" readonly autocomplete="off" spellcheck="false">
        </div>
        <div class="card-footer"><a class="btn btn-primary" href="{{ route('admin.keys.show', ['integrationKeyId' => $made->integrationKey->id]) }}">Go to the key</a></div>
    </section>
</x-layouts.admin>
