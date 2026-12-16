{{--
    The one page for an emailed link that does not work (App\Services\SignIn\LinkPages::notWorking()), drawn at the address it was asked at,
    or, where the server refused to open it for another reason, that refusal in its words.
--}}
<x-layouts.public title="This link does not work" width="reading">
    <x-page-header title="This link does not work" />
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
                <x-button :href="\App\Support\SignIn\LinkPaths::RESET">Choose a new password</x-button>
            </div>
        </div>
    </div>
</x-layouts.public>
