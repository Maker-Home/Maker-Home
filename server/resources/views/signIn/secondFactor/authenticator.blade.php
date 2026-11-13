{{--
    Setting up an authenticator app (docs/design.md SEC-2): the new secret, as a QR code the server drew
    as an inline image and as text to type in, and the first code the app makes from it. Nothing counts
    until that code is confirmed.
--}}
@extends('signIn.layout')

@section('title', 'Set up an authenticator app')

@section('content')
    <p>Scan this code with your authenticator app, or type the key below into it.</p>
    <figure data-testid="qr-code">{!! $qrCode !!}</figure>
    <p>Key: <code data-testid="secret">{{ $secret }}</code></p>
    <p>Keep this key to yourself. It is shown only while you set the app up.</p>
    <form method="post" action="/signIn/security/secondFactor/authenticator/confirm">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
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
