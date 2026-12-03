{{--
    The page the link sent to an old sign-in address leads to (App\Http\Controllers\SignIn\Links\ShowUndoAddress):
    what the press does, naming nobody, and the press, which names the opening it was drawn for. Opening it
    does nothing.
--}}
<x-layouts.public title="Put your sign-in address back" width="reading">
    <x-page-header title="Put your sign-in address back" />
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    @if ($anotherOpening)
        @include('signIn.links.anotherOpening')
    @endif
    <div class="card">
        <div class="card-body">
            <p data-testid="undoAddressWords">Press the button to make this address your sign-in address again. Every device signed in to the account is signed out, and the address that replaced it no longer signs in.</p>
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::UNDO_ADDRESS }}" data-mh-page>
                @csrf
                <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                <x-button variant="primary">Put this address back</x-button>
            </form>
        </div>
    </div>
</x-layouts.public>
