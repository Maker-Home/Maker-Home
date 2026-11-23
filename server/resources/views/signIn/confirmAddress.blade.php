{{--
    The page the link sent to a new sign-in address opens (docs/design.md MEM-21, SEC-32): the press
    confirms the address from there. It says that messages go there too only where the change moves them.
--}}
@extends('signIn.layout')

@section('title', 'Confirm your new sign-in address')

@section('content')
    <p>Press the button to sign in with <strong>{{ $address }}</strong> from now on.@if ($messagesMove) We will send your messages there too.@endif</p>
    <form method="post" action="/signIn/confirmAddress">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Confirm this address</button></p>
    </form>
@endsection
