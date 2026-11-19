{{--
    The page a sign-in link leads to (App\Http\Controllers\SignIn\Links\ShowEmailedLink): whose sign-in it
    is, whose sign-in in this browser a press replaces, and the press, which names the opening it was drawn
    for. Opening it does nothing.
--}}
<x-layouts.public title="Sign in with your link" width="reading">
    <div class="page-header d-print-none">
        <h1 class="page-title">Sign in with your link</h1>
    </div>
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    @if ($anotherOpening)
        @include('signIn.links.anotherOpening')
    @endif
    <div class="card">
        <div class="card-body">
            <p data-testid="linkFor">This link signs in {{ $opened->name }}@if ($opened->signInAddress !== null), {{ $opened->signInAddress }}@endif.</p>
            @if ($opened->replaces !== null)
                <p data-testid="linkReplaces">This browser is signed in as {{ $opened->replaces }}. Signing in with the link signs {{ $opened->replaces }} out here.</p>
            @endif
            <p>Press Sign in to sign in on this browser. If this is not you, close this page: nothing has happened.</p>
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::EMAILED_LINK }}" data-mh-page>
                @csrf
                <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                <button type="submit" class="btn btn-primary">Sign in</button>
            </form>
        </div>
    </div>
</x-layouts.public>
