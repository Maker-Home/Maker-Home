{{--
    The page that says the old sign-in address is back (docs/design.md MEM-21, R95, R241). The undo forgets
    the password and removes any second factor added since the change, since whoever moved the address may
    have set them, so it offers the link that sets a new password.
--}}
@extends('signIn.layout')

@section('title', 'Your sign-in address is back')

@section('content')
    <p data-testid="address-undone">This address is your sign-in address again, and every device that was signed in is signed out.</p>
    <p>Your password no longer signs you in, and any second factor added since the change was removed. Choose a new password now.</p>
    <p><a href="/signIn/reset" data-testid="reset-link">Get a link to choose a new password</a></p>
@endsection
