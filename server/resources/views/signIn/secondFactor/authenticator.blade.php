{{--
    Setting up an authenticator app (docs/design.md SEC-2): the new secret, as a QR code the server drew
    as an inline image and as text to type in, the first time the page is drawn and never again, and the
    first code the app makes from it. Nothing counts until that code is confirmed. The form carries the
    set-up it was drawn for, so one replaced by a newer set-up in another tab is known.
--}}
@extends('signIn.layout')

@section('title', 'Set up an authenticator app')

@section('content')
    @if ($secret !== null)
        <p>Scan this code with your authenticator app, or type the key below into it.</p>
        <figure data-testid="qr-code">{!! $qrCode !!}</figure>
        <p>Key: <code data-testid="secret">{{ $secret }}</code></p>
        <p>Keep this key to yourself. It is shown only this once.</p>
    @else
        <p data-testid="secret-shown">The key was shown once, when this set-up began. Type the code your app shows now. If you did not add the key to your app, <a href="/signIn/security/secondFactor">start again</a>.</p>
    @endif
    <form method="post" action="/signIn/security/secondFactor/authenticator/confirm">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <input type="hidden" name="setUp" value="{{ $setUp }}">
        <p>
            <label for="authenticator-name">What to call it, such as the phone it is on</label>
            <input id="authenticator-name" name="name" type="text" required maxlength="100" value="{{ old('name') }}">
        </p>
        <p>
            <label for="authenticator-code">The code your app shows now</label>
            <input id="authenticator-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="64">
        </p>
        <p><button type="submit">Confirm and set it up</button></p>
    </form>
    <p><a href="/signIn/security/secondFactor">Not now</a></p>
@endsection
