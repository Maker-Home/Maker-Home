{{--
    The sign-in page (docs/design.md API-13, SEC-16, SEC-20, SEC-70): Sign in with a passkey first, then,
    under "or", the email address, the password and Sign in, and under them the ways to a reset and to the
    page that sends a sign-in link. Every way is offered to every address alike, and a refusal never says
    which part was wrong.

    The passkey's challenge is in its form's data-options attribute, for the pages' passkey script, which
    answers it when the button is pressed and, where the browser offers passkeys in its autofill, asks for
    one as soon as the page loads, through the address field (autocomplete "username webauthn"). The
    button is drawn switched off, and the script switches it on: with scripts off it stays off and the page
    says that a passkey needs them. On a page reached by an IP address no passkey is offered.

    While a step of signing in asks a check of the caller (SEC-15), the password form draws it
    (signIn.challenge) and sends its answer, and Sign in is switched off until the check answers.
--}}
@extends('signIn.layout')
@inject('sampleAdmin', \App\Support\SignInPages\SampleAdmin::class)

@section('title', 'Sign in')

@section('content')
    @if ($passkeyOptions !== null)
        <form method="post" action="/signIn/passkey" data-passkey="signIn" data-options="{{ $passkeyOptions }}" data-testid="passkey-sign-in">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" name="answer" value="">
            <p role="alert" data-passkey-problem hidden></p>
            <noscript><p data-testid="passkey-needs-script">Signing in with a passkey needs JavaScript enabled in this browser. Your email address and password work without it.</p></noscript>
            <p><button type="submit" disabled data-passkey-button>Sign in with a passkey</button></p>
        </form>
        <p class="mh-sign-in-or" aria-hidden="true">or</p>
    @endif
    <form method="post" action="/signIn/password">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
@if ($sampleAdmin->isOffered())
@foreach ($sampleAdmin->shortSignIns() as $shortName => $password)
        <p>On this development machine you can sign in as {{ $shortName }} with the password {{ $password }}.</p>
@endforeach
@endif
        <p>
            <label for="password-address">Email address</label>
            <input id="password-address" name="address" type="{{ $sampleAdmin->isOffered() ? 'text' : 'email' }}" autocomplete="username webauthn" required value="{{ old('address') }}">
        </p>
        <p>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </p>
        @include('signIn.challengeField')
        @include('signIn.challenge')
        <p><button type="submit" class="mh-sign-in-secondary" @if (($challenge ?? null) !== null) disabled data-mh-challenge-send @endif>Sign in</button></p>
    </form>
    <p class="mh-sign-in-links">
        <a href="/signIn/reset">Forgot your password?</a>
        <a href="/signIn/link" data-testid="link-form">Email me a sign-in link</a>
    </p>
    @if ($passkeyOptions !== null)
        <script src="{{ $passkeyScript }}" defer></script>
    @endif
@endsection
