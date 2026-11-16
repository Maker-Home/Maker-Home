{{--
    The page a claim's link opens (docs/design.md MIG-4, W-72, SEC-20): a first password of at least the
    length the account asks, with no rule about types of character. Nothing of the record is shown here.
--}}
@extends('signIn.layout')

@section('title', 'Set up your sign-in')

@section('content')
    <p data-testid="claim">Choose a password to set up your sign-in. You sign in with the address this link was sent to. Once your sign-in is set, you see your record.</p>
    <p>Your password needs at least {{ $minPasswordLength }} characters.@if ($suggestedPasswordLength !== null) We suggest {{ $suggestedPasswordLength }} or more.@endif Any characters will do: a few words make a good one.</p>
    <form method="post" action="/signIn/claim">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="claim-password">Password</label>
            <input id="claim-password" name="password" type="password" autocomplete="new-password" required minlength="{{ $minPasswordLength }}">
        </p>
        <p>
            <label for="claim-password-again">The same password again</label>
            <input id="claim-password-again" name="passwordAgain" type="password" autocomplete="new-password" required>
        </p>
        <p><button type="submit">Set up my sign-in</button></p>
    </form>
@endsection
