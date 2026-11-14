{{--
    The page the link sent to an address for messages opens (docs/design.md SEC-14, R80, R242): it says
    what pressing does and names nobody, since the address may be somebody else's.
--}}
@extends('signIn.layout')

@section('title', 'Confirm an address for notices')

@section('content')
    <p>Someone gave <strong>{{ $address }}</strong> as the address for notices about a member's record.</p>
    <p>If you press the button, those notices will come to this address. If you do not know why you were asked, close this page: nothing is sent here until it is confirmed.</p>
    <form method="post" action="/signIn/confirmMessageAddress">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Send notices to this address</button></p>
    </form>
@endsection
