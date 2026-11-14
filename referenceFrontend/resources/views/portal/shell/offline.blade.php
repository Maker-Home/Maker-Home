{{--
    The generic offline page (App\Http\Controllers\Portal\Shell\ShowOffline), which the service worker keeps
    and shows when the portal opens with no network (POR-3). It holds nothing of a person: the portal's
    script fills each data-field from what it kept on the phone, with textContent, and shows the part that
    fits. Nothing here is drawn from the API.
--}}
<x-layouts.portal title="Offline" :offline="true">
    <div class="alert alert-warning" role="status" data-testid="offlineBanner">
        You are offline. This is what was kept on this phone at your last visit. Anything that needs the network waits until you are back online.
    </div>
    <section class="card" aria-labelledby="offlineTitle" data-mh-offline data-testid="offlineShell">
        <div class="card-header"><h1 class="card-title h2" id="offlineTitle">Your membership</h1></div>
        <div class="card-body">
            <div data-field="kept" hidden>
                <p class="h3" data-field="name"></p>
                <p data-field="standing"></p>
                <p class="mb-0 text-secondary">Checked <span data-field="checked"></span>.</p>
            </div>
            <p class="mb-0" data-field="nothingKept">Nothing about you is kept on this phone. Open the portal once with the network on.</p>
        </div>
    </section>
</x-layouts.portal>
