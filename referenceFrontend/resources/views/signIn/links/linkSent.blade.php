{{--
    What every request for a link is told, whether or not the address is on file
    (App\Http\Controllers\SignIn\Links\ShowLinkSent).
--}}
<x-layouts.public title="Check your email" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Check your email</h1>
    </div>
    <div class="card">
        <div class="card-body">
            <p data-testid="link-sent">If that address can sign in here, a link is on its way to it. Open it in this browser within a few minutes: it works once. Asking again leaves an earlier link working.</p>
            <p class="mb-0"><a href="{{ \App\Support\SignIn\LinkPaths::SIGN_IN }}">Back to sign in</a></p>
        </div>
    </div>
</x-layouts.public>
