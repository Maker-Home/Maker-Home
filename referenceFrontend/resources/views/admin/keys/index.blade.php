{{--
    The integration keys (App\Http\Controllers\Admin\Keys\ListIntegrationKeys), filtered and a page at a
    time, each with how it stands and, for a key that signs people in, the client it serves ($clientNames,
    each client's name by its id).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin title="Integration keys">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">Integration keys</h1></div>
            <div class="col-auto"><a class="btn btn-primary" href="{{ route('admin.keys.new') }}">New key</a></div>
        </div>
    </div>
    <x-admin.flash />
    <section class="card mb-3" aria-labelledby="keyFiltersTitle">
        <div class="card-header"><h2 class="card-title" id="keyFiltersTitle">Show</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.keys.index') }}" class="row g-2 align-items-end">
                @foreach (['quiet' => ['Gone quiet', $quiet], 'revoked' => ['Revoked', $revoked], 'readsPersonalData' => ['Reads personal data', $readsPersonalData], 'outlivesMaker' => ['Outlived its maker', $outlivesMaker]] as $filter => [$label, $value])
                    <div class="col-12 col-sm-6 col-lg">
                        <label class="form-label" for="filter-{{ $filter }}">{{ $label }}</label>
                        <select class="form-select" id="filter-{{ $filter }}" name="{{ $filter }}">
                            <option value="" @selected($value === null)>Either</option>
                            <option value="yes" @selected($value === true)>Yes</option>
                            <option value="no" @selected($value === false)>No</option>
                        </select>
                    </div>
                @endforeach
                <div class="col-12 col-lg-auto"><button type="submit" class="btn btn-outline-primary w-100">Show these</button></div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="keysTitle" data-testid="integrationKeys">
        <div class="card-header"><h2 class="card-title" id="keysTitle">Keys</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The keys, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Name</th><th scope="col">Public id</th><th scope="col">Last called</th><th scope="col">Ends</th><th scope="col">State</th><th scope="col">Signs people in</th></tr>
                </thead>
                <tbody>
                    @forelse ($keys->items as $key)
                        <tr>
                            <td><a href="{{ route('admin.keys.show', ['integrationKeyId' => $key->id]) }}">{{ $key->name }}</a></td>
                            <td><code>{{ $key->publicId }}</code></td>
                            <td>{{ $moments->show($key->lastCalledAt) }}</td>
                            <td>{{ $moments->show($key->endsAt, 'No end') }}</td>
                            <td><x-admin.key-state :key="$key" /></td>
                            <td><x-admin.key-client :key="$key" :name="$key->clientId === null ? null : ($clientNames[$key->clientId] ?? null)" none="No" /></td>
                        </tr>
                    @empty
                        <tr><td colspan="6">No keys.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$keys->nextCursor" label="Pages of the keys" /></div>
    </section>
</x-layouts.admin>
