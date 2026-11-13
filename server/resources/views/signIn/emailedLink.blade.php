{{--
    The page an emailed sign-in link opens (docs/design.md SEC-20, SEC-32): opening it does nothing; the
    press signs this browser in.
--}}
@extends('signIn.layout')

@section('title', 'Sign in with your link')

@section('content')
    <p>Press the button to sign in on this browser.</p>
    <form method="post" action="/signIn/emailedLink">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Sign in</button></p>
    </form>
@endsection
