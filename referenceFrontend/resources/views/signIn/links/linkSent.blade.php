{{--
    What every request for a link is told, whether or not the address is on file,
    drawn in place of the form by the page it was asked from
    (App\Http\Controllers\SignIn\Links\ShowLinkRequest, ShowReset).
--}}
<x-layouts.public title="Check your email" width="reading">
    <x-page-header title="Check your email" />
    <div class="card">
        <div class="card-body">
            <p data-testid="link-sent">If that address can sign in here, a link is on its way to it. Open it in this browser within a few minutes: it works once. Asking again leaves an earlier link working.</p>
            <p class="mb-0"><a href="{{ \App\Support\SignIn\LinkPaths::SIGN_IN }}">Back to sign in</a></p>
        </div>
    </div>
</x-layouts.public>
