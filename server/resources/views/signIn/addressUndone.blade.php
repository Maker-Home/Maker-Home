{{--
    The page that says the old sign-in address is back (docs/design.md MEM-21, R95). Whoever moved the
    address may have changed the password too, so it offers the link that sets a new one.
--}}
@extends('signIn.layout')

@section('title', 'Your sign-in address is back')

@section('content')
    <p data-testid="address-undone">This address is your sign-in address again, and every device that was signed in is signed out.</p>
    <p>If you did not change your password either, choose a new one now.</p>
    <p><a href="/signIn/reset" data-testid="reset-link">Get a link to choose a new password</a></p>
@endsection
