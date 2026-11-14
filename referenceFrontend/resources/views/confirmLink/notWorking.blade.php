{{--
    A fresh proof's emailed link that is used, has run out, or whose proof waits no more
    (App\Http\Controllers\ConfirmLink\ShowOpenedProofLink). Nothing was given.
--}}
<x-layouts.public title="This link does not work">
    <div class="page-header d-print-none">
        <h1 class="page-title">This link does not work</h1>
    </div>
    <div class="card" data-testid="confirmLinkNotWorking">
        <div class="card-body">
            <p class="mb-0">The link was used already or has run out. Nothing was done. Start again from the page you were on, and ask for a new link if you need one.</p>
        </div>
    </div>
</x-layouts.public>
