{{--
    The page an emailed security reauthentication's link opens (docs/design.md SEC-59): it says which change the
    press allows; opening it does nothing.
--}}
@extends('signIn.layout')

@section('title', 'Confirm it is you')

@section('content')
    <p data-testid="security-change">Press the button to confirm it is you, so that you can {{ $change }} on this browser. It allows that one change, within a few minutes.</p>
    <form method="post" action="/signIn/securityLink">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Confirm it is me</button></p>
    </form>
@endsection
