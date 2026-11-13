{{--
    The page an action that needs a fresh proof leads to (App\Http\Controllers\FreshProof\ShowFreshProof):
    a link to the server's proof page, which says in the server's own words what is about to be done.
--}}
<x-layouts.admin title="Prove it is you">
    <div class="page-header d-print-none">
        <h1 class="page-title">Prove it is you</h1>
    </div>
    <div class="card" data-testid="giveProof">
        <div class="card-body">
            <p>This action asks you to prove it is you again, for this one time. The sign-in page says what is about to be done. You come back here to finish.</p>
            <a class="btn btn-primary" href="{{ $pending->proofAddress }}">Prove it is you</a>
        </div>
    </div>
</x-layouts.admin>
