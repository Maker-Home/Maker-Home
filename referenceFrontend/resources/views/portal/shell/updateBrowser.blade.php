{{--
    The page for a browser the kit cannot serve (App\Http\Controllers\Portal\Shell\ShowUpdateBrowser): plain
    words, the page shell alone, and no script of the portal's, so the browser is never sent on again.
--}}
<x-layouts.page title="Update your browser">
    <div class="page-header d-print-none">
        <h1 class="page-title">Update your browser</h1>
    </div>
    <div class="card" data-testid="updateBrowser">
        <div class="card-body">
            <p>This browser is too old for the member portal. Update it, or the phone's system, to the newest version, then open the portal again.</p>
            <p class="mb-0">Until then, sign in from another device.</p>
        </div>
    </div>
</x-layouts.page>
