{{--
    The page the link sent to an address for messages opens (docs/design.md SEC-14, R80): the press
    confirms the address is the person's.
--}}
@extends('signIn.layout')

@section('title', 'Confirm the address for your messages')

@section('content')
    <p>Press the button to confirm that messages may come to <strong>{{ $address }}</strong>.</p>
    <form method="post" action="/signIn/confirmMessageAddress">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Confirm this address</button></p>
    </form>
@endsection
