{{--
    Signing out (docs/design.md SEC-21): a press while signed in; the word that the browser is signed out
    otherwise.
--}}
@extends('signIn.layout')

@section('title', $name === null ? 'Signed out' : 'Sign out')

@section('content')
    @if ($name === null)
        <p data-testid="signed-out">You are signed out on this browser.</p>
        <p><a href="/signIn">Sign in</a></p>
    @else
        <p>You are signed in as {{ $name }}. Press the button to sign out on this browser.</p>
        <form method="post" action="/signIn/signOut">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <p><button type="submit">Sign out</button></p>
        </form>
    @endif
@endsection
