{{--
    The page that says an address for messages is confirmed (SEC-14).
--}}
@extends('signIn.layout')

@section('title', 'Address confirmed')

@section('content')
    <p data-testid="message-address-confirmed">Thank you. The address is confirmed, and messages go to it as they should.</p>
@endsection
