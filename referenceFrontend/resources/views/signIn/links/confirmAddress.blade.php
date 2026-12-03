{{--
    The page the link sent to a new sign-in address leads to (App\Http\Controllers\SignIn\Links\ShowConfirmAddress):
    the address about to become the sign-in address, that messages go there too only where the server said
    so, and the press, which names the opening it was drawn for. Opening it does nothing.
--}}
<x-layouts.public title="Confirm your new sign-in address" width="reading">
    <x-page-header title="Confirm your new sign-in address" />
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    @if ($anotherOpening)
        @include('signIn.links.anotherOpening')
    @endif
    <div class="card">
        <div class="card-body">
            <p data-testid="confirmAddressFor">Press the button to sign in with <strong>{{ $opened->address }}</strong> from now on.@if ($opened->messagesMove) We will send your messages there too.@endif</p>
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::CONFIRM_ADDRESS }}" data-mh-page>
                @csrf
                <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                <x-button variant="primary">Confirm this address</x-button>
            </form>
        </div>
    </div>
</x-layouts.public>
