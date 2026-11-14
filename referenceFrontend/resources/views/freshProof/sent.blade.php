{{--
    A form already sent again after a proof, sent a second time: a second press of Finish
    (App\Http\Middleware\ResumeAfterFreshProof). Nothing was sent this time. A secret the first sending
    made is shown once, on the page that answered it, and cannot be shown again.
--}}
<x-layouts.admin title="Already sent">
    <div class="page-header d-print-none">
        <h1 class="page-title">Already sent</h1>
    </div>
    <div class="card" data-testid="alreadySent">
        <div class="card-body">
            <p>What you asked was sent when Finish was first pressed, and nothing was sent again. If it made a key, a token or a secret that you did not see, it cannot be shown again: replace it, and the new one is shown.</p>
            <a class="btn btn-secondary" href="{{ route('admin.home') }}">Back to the admin home</a>
        </div>
    </div>
</x-layouts.admin>
