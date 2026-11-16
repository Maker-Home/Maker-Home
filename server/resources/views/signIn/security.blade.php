{{--
    The security page (docs/design.md API-13, R37, SEC-20, MEM-21): a signed-in person changes their own
    password and sign-in address here, and goes on to the page of their second factors. Each change asks
    for the password in use, or, for a person with no second factor, an emailed link pressed in this
    browser for that change, in place of it.
--}}
@extends('signIn.layout')

@section('title', 'Sign-in and security')

@section('content')
    <p>Signed in as <span data-testid="signed-in-as">{{ $name }}</span>@if ($signInAddress !== null), with {{ $signInAddress }}@endif.</p>
    <section aria-labelledby="change-password">
        <h2 id="change-password">Change your password</h2>
        <p>A password needs at least {{ $minPasswordLength }} characters.@if ($suggestedPasswordLength !== null) We suggest {{ $suggestedPasswordLength }} or more.@endif</p>
        @if ($passwordProven)
            <p data-testid="password-link-proven">The link you opened confirms it is you, for this change.</p>
        @endif
        <form method="post" action="/signIn/security/password">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            @unless ($passwordProven)
                <p>
                    <label for="current-password">Your password now</label>
                    <input id="current-password" name="currentPassword" type="password" autocomplete="current-password">
                </p>
            @endunless
            <p>
                <label for="security-new-password">New password</label>
                <input id="security-new-password" name="password" type="password" autocomplete="new-password" required minlength="{{ $minPasswordLength }}">
            </p>
            <p>
                <label for="security-new-password-again">The same password again</label>
                <input id="security-new-password-again" name="passwordAgain" type="password" autocomplete="new-password" required>
            </p>
            <p><button type="submit">Change the password</button></p>
        </form>
        @if ($offersLink && ! $passwordProven)
            <form method="post" action="/signIn/security/link">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="hidden" name="change" value="password">
                <p><button type="submit">Email me a link instead of my password</button></p>
            </form>
        @endif
    </section>
    <section aria-labelledby="change-address">
        <h2 id="change-address">Change your sign-in address</h2>
        <p>A link is sent to the new address, and the change is made once it is opened there.</p>
        @if ($addressProven)
            <p data-testid="address-link-proven">The link you opened confirms it is you, for this change.</p>
        @endif
        <form method="post" action="/signIn/security/signInAddress">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            @unless ($addressProven)
                <p>
                    <label for="address-password">Your password now</label>
                    <input id="address-password" name="currentPassword" type="password" autocomplete="current-password">
                </p>
            @endunless
            <p>
                <label for="new-address">New email address</label>
                <input id="new-address" name="address" type="email" autocomplete="email" required>
            </p>
            <p><button type="submit">Send the link</button></p>
        </form>
        @if ($offersLink && ! $addressProven)
            <form method="post" action="/signIn/security/link">
                <input type="hidden" name="_token" value="{{ csrf_token() }}">
                <input type="hidden" name="change" value="signInAddress">
                <p><button type="submit">Email me a link to change my sign-in address</button></p>
            </form>
        @endif
    </section>
    <section aria-labelledby="second-factor">
        <h2 id="second-factor">Your second factor</h2>
        <p><a href="{{ $secondFactorPage }}">Set up or remove an authenticator app, a passkey or a security key, and your recovery codes</a></p>
    </section>
    <p><a href="/signIn/signOut">Sign out</a></p>
    @if ($back !== null)
        <p><a href="{{ $back['address'] }}" data-testid="back">Back to {{ $back['client'] }}</a></p>
    @endif
@endsection
