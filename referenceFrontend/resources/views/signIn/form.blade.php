{{--
    The sign-in page (App\Services\SignIn\SignInFormPage, docs/design.md SEC-70): one card. Sign in with a
    passkey first, then, under "or", the frontend's own password form (<x-feature::signIn.sign-in-form>):
    the email address, the password and Sign in. Under them the ways to the reset page and to the page
    that sends a sign-in link, each a page of the link's own.

    The passkey's form carries the challenge's options for the frontend's passkey script, which answers
    them when the button is pressed and, where the browser offers passkeys in its autofill, asks for one as
    soon as the page loads, through the address field (autocomplete "username webauthn"). The button is
    drawn disabled, and the script enables it: with scripts off it stays disabled and the page says that a
    passkey needs them. Where the server gave no challenge, or on a page reached by an IP address, no
    passkey is offered.

    Straight after a sign-out the server could not be told of, a warning above the card says what that
    leaves (App\Services\SignIn\SignInFormPage::SIGN_OUT_NOT_FINISHED).

    The password field is always drawn empty; after a refusal only the address is put back. A refusal of a
    passkey is drawn above its button, and one of a password above the password's fields, in the server's
    own words, each sentence once.
--}}
@php
    $passkeyFieldWords = $passkeyRefusal === null ? [] : array_values(array_unique(array_filter($passkeyRefusal->fields, static fn (string $words): bool => $words !== $passkeyRefusal->message)));
@endphp
<x-layouts.public title="Sign in" width="reading">
    @if ($passkeyOptions !== null)
        <x-slot:scripts>
            <script src="/assets/passkey.js?v={{ (int) filemtime(public_path('assets/passkey.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header title="Sign in" />
    @if ($signOutNotFinished)
        <x-alert tone="warning" role="alert" data-testid="signOutNotFinished">
            You are signed out of this site, and this browser will not be signed back in by itself.
            The member system could not be told just now, so your sign-in there lasts until it ends by itself.
            To end it sooner, sign in again later and sign out, or end it from Sign-in and security on another device.
        </x-alert>
    @endif
    <div class="card" data-testid="signInCard">
        <div class="card-body">
            @if ($passkeyOptions !== null)
                @if ($passkeyRefusal !== null)
                    <x-alert tone="danger" data-testid="passkeySignInError" data-code="{{ $passkeyRefusal->code }}">
                        <h2 class="alert-title h4">{{ $passkeyRefusal->message }}</h2>
                        @if ($passkeyFieldWords !== [])
                            <ul class="mb-0">
                                @foreach ($passkeyFieldWords as $fieldMessage)
                                    <li>{{ $fieldMessage }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </x-alert>
                @endif
                <form method="post" action="{{ route('signIn.passkey') }}" data-mh-passkey="signIn" data-mh-passkey-options="{{ $passkeyOptions }}" data-testid="passkeySignIn">
                    @csrf
                    <input type="hidden" name="answer" value="">
                    <p class="text-danger" role="alert" data-mh-passkey-problem hidden></p>
                    <noscript><p data-testid="passkeyNeedsScript">Signing in with a passkey needs JavaScript enabled in this browser. Your email address and password work without it.</p></noscript>
                    <x-button variant="primary" icon="key" class="w-100" disabled data-mh-passkey-button testid="passkeySignInButton">Sign in with a passkey</x-button>
                </form>
                <div class="hr-text">or</div>
            @endif
            <x-feature::signIn.sign-in-form id="signIn" :address="$address" :refusal="$refusal" testid="signInForm" level="2" webauthn secondary />
            <div class="d-flex flex-wrap justify-content-between gap-2 mt-3">
                <a href="{{ \App\Support\SignIn\LinkPaths::RESET }}">Forgot your password?</a>
                <a href="{{ \App\Support\SignIn\LinkPaths::LINK_REQUEST }}" data-testid="linkRequestLink">Email me a sign-in link</a>
            </div>
        </div>
    </div>
</x-layouts.public>
