{{--
    A request from a browser whose request before it is still being answered (docs/design.md R128): the
    pages answer one browser's requests one at a time, and this one waited its time. Nothing was checked,
    counted or kept.
--}}
@extends('signIn.layout')

@section('title', 'One moment')

@section('content')
    <p data-testid="problem">This browser sent another request a moment ago, and it is still being answered. Wait a moment, then go back and try again.</p>
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
