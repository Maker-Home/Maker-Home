{{--
    A reauthentication's emailed link opened in a browser that is not signed in to the session that asked
    (App\Http\Controllers\ConfirmLink\ShowOpenedReauthenticationLink, SEC-59). Nothing was given. It belongs to no
    kept form here, so it is drawn in the public layout.
--}}
<x-layouts.public title="Open the link where you are signed in">
    <x-page-header title="Open the link where you are signed in" />
    <div class="card" data-testid="confirmLinkElsewhere">
        <div class="card-body">
            <p class="mb-0">This link confirms an action you started in another browser, or before you signed in again. Nothing was done. Open the link in the browser where you are signed in and asked for it, or start again from the page you were on.</p>
        </div>
    </div>
</x-layouts.public>
