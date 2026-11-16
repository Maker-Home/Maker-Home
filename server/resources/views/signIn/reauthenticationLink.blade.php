{{--
    The page an emailed link for a reauthentication opens (docs/design.md SEC-59, SEC-32): the press gives the
    reauthentication.
--}}
@extends('signIn.layout')

@section('title', 'Confirm it is you')

@section('content')
    <p>You are about to do this:</p>
    <p data-testid="reauthentication-action"><strong>{{ $action }}</strong></p>
    @if ($records !== [])
        <p>For: @foreach ($records as $record)<code>{{ $record }}</code>@if (! $loop->last), @endif @endforeach</p>
    @endif
    <form method="post" action="/signIn/reauthenticationLink">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">Confirm</button></p>
    </form>
@endsection
