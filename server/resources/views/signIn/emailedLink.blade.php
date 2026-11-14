{{--
    The page an emailed sign-in link opens (docs/design.md SEC-20, SEC-32): it says whose sign-in it is,
    and that pressing replaces the sign-in of anybody else this browser is signed in as. Opening it does
    nothing; the press signs this browser in.
--}}
@extends('signIn.layout')

@section('title', 'Sign in with your link')

@section('content')
    <p data-testid="signs-in-as">This link signs in {{ $name }}@if ($address !== null), {{ $address }}@endif.</p>
    @if ($replaces !== null)
        <p data-testid="replaces">This browser is signed in as {{ $replaces }}. Pressing the button signs that out and signs in {{ $name }} instead.</p>
    @endif
    <p>Press the button to sign in on this browser. If this is not you, close this page: nothing has happened.</p>
    <form method="post" action="/signIn/emailedLink">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Sign in</button></p>
    </form>
@endsection
