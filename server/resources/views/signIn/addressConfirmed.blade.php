{{--
    The page that says a new sign-in address is confirmed (docs/design.md MEM-21).
--}}
@extends('signIn.layout')

@section('title', 'Address confirmed')

@section('content')
    <p data-testid="address-confirmed">Thank you. The address is confirmed. A notification is sent to the address it replaces.</p>
    <p><a href="/signIn">Sign in</a></p>
@endsection
