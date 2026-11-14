{{--
    The page the link sent to an old sign-in address opens (docs/design.md MEM-21): opening it does
    nothing; the press puts this address back and signs the person out everywhere.
--}}
@extends('signIn.layout')

@section('title', 'Put your sign-in address back')

@section('content')
    <p>Press the button to make this address your sign-in address again. Every device signed in to the account is signed out, and the address that replaced it no longer signs in.</p>
    <form method="post" action="/signIn/undoAddress">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Put this address back</button></p>
    </form>
@endsection
