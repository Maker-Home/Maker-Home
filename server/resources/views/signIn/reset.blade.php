{{--
    The page that asks for a link to choose a new password (docs/design.md SEC-16, SEC-20).
--}}
@extends('signIn.layout')

@section('title', 'Choose a new password')

@section('content')
    <p>Give the address you sign in with, and a link to choose a new password is sent to it.</p>
    <form method="post" action="/signIn/reset">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="reset-address">Email address</label>
            <input id="reset-address" name="address" type="email" autocomplete="username" required>
        </p>
        <p><button type="submit">Send me a link</button></p>
    </form>
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
