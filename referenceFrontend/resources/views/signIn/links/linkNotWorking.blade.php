{{--
    The one page for an emailed link that does not work (App\Http\Controllers\SignIn\Links\ShowLinkNotWorking),
    or, where the server refused to open it for another reason, that refusal in its words.
--}}
<x-layouts.public title="This link does not work" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">This link does not work</h1>
    </div>
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    <div class="card">
        <div class="card-body">
            @if ($refusal === null)
                <p data-testid="linkNotWorking">This link has been used already, has expired, or was opened in another browser. Ask for a new one, and open it in the browser you asked from.</p>
            @else
                <p>Open the link from your email again in a few minutes, or ask for a new one.</p>
            @endif
            <div class="btn-list">
                <x-button variant="primary" :href="\App\Support\SignIn\LinkPaths::SIGN_IN">Sign in</x-button>
                <a class="btn btn-secondary" href="{{ \App\Support\SignIn\LinkPaths::RESET }}">Choose a new password</a>
            </div>
        </div>
    </div>
</x-layouts.public>
