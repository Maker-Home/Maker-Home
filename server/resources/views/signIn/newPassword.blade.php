{{--
    The page a set-up link or a reset link opens (docs/design.md SEC-20, OPS-31): a password of at least
    the length the account asks, with no rule about types of character.
--}}
@extends('signIn.layout')

@section('title', $setUp ? 'Set your password' : 'Choose a new password')

@section('content')
    <p>Your password needs at least {{ $minPasswordLength }} characters.@if ($suggestedPasswordLength !== null) We suggest {{ $suggestedPasswordLength }} or more.@endif Any characters will do: a few words make a good one.</p>
    <form method="post" action="/signIn/newPassword">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="new-password">New password</label>
            <input id="new-password" name="password" type="password" autocomplete="new-password" required minlength="{{ $minPasswordLength }}">
        </p>
        <p>
            <label for="new-password-again">The same password again</label>
            <input id="new-password-again" name="passwordAgain" type="password" autocomplete="new-password" required>
        </p>
        <p><button type="submit">Save the password and sign in</button></p>
    </form>
@endsection
