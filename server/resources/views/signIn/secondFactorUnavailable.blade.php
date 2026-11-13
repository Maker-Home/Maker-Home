{{--
    The page a person with a second factor is sent to while no second factor can be checked here
    (docs/design.md SEC-2): nothing is finished on one factor.
--}}
@extends('signIn.layout')

@section('title', 'Second factor needed')

@section('content')
    <p data-testid="second-factor-unavailable">Your account asks for a second factor, and it cannot be checked here yet, so you are not signed in and nothing was changed. Ask an admin for help.</p>
@endsection
