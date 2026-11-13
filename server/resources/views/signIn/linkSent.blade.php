{{--
    What every request for a link is told, whether or not the address is on file (docs/design.md SEC-16).
--}}
@extends('signIn.layout')

@section('title', 'Check your email')

@section('content')
    <p data-testid="link-sent">If that address is known, a link has been sent to it. It works once, within minutes. Asking again leaves an earlier link working.</p>
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
