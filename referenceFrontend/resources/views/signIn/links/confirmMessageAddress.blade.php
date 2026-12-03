{{--
    The page the link sent to an address for messages leads to
    (App\Http\Controllers\SignIn\Links\ShowConfirmMessageAddress): what the press does, naming nobody, since the
    address may be somebody else's, and the press, which names the opening it was drawn for. Opening it does
    nothing.
--}}
<x-layouts.public title="Confirm an address for notifications" width="reading">
    <x-page-header title="Confirm an address for notifications" />
    @if ($refusal !== null)
        @include('signIn.links.refusal', ['refusal' => $refusal])
    @endif
    @if ($anotherOpening)
        @include('signIn.links.anotherOpening')
    @endif
    <div class="card">
        <div class="card-body">
            <p data-testid="confirmMessageAddressFor">Someone gave <strong>{{ $opened->address }}</strong> as the address for notifications about a member's record.</p>
            <p>If you press the button, those notifications will be sent to this address. If you do not know why you were asked, close this page: nothing is sent here until it is confirmed.</p>
            <form method="post" action="{{ \App\Support\SignIn\LinkPaths::CONFIRM_MESSAGE_ADDRESS }}" data-mh-page>
                @csrf
                <input type="hidden" name="{{ \App\Support\SignIn\OpenedLink::FIELD }}" value="{{ $opened->openingId }}">
                <x-button variant="primary">Send notifications to this address</x-button>
            </form>
        </div>
    </div>
</x-layouts.public>
