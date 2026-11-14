{{--
    A confirmation by emailed link with nothing waiting for it in this browser: no link landed, the action
    that asked for it is no longer kept here, or what the dialog sent was not whole
    (App\Http\Controllers\ConfirmLink). Nothing was done.
--}}
<x-layouts.public title="Nothing to confirm">
    <div class="page-header d-print-none">
        <h1 class="page-title">Nothing to confirm</h1>
    </div>
    <div class="card" data-testid="confirmLinkNothing">
        <div class="card-body">
            <p class="mb-0">Nothing in this browser waits for this confirmation. It may have been done already. Start again from the page you were on.</p>
        </div>
    </div>
</x-layouts.public>
