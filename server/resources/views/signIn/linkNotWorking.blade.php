{{--
    The one page for a link or a reauthentication that does not work, whether it was never given, has been used, or
    has run out (docs/design.md SEC-20, SEC-32).
--}}
@extends('signIn.layout')

@section('title', 'This link does not work')

@section('content')
    <p data-testid="link-not-working">This link has been used already, has run out, or was not one we sent. Ask for a new one.</p>
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
