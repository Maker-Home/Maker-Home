{{--
    The page where a reauthentication is given (docs/design.md SEC-59): it says in the server's own words what
    is about to be done, and takes the person's password, where they have one, or sends them a new link,
    the ways Reauthenticating::waysFor() offers.
--}}
@extends('signIn.layout')

@section('title', 'Confirm it is you')

@section('content')
    <p>You are about to do this:</p>
    <p data-testid="reauthentication-action"><strong>{{ $action }}</strong></p>
    @if ($records !== [])
        <p>For: @foreach ($records as $record)<code>{{ $record }}</code>@if (! $loop->last), @endif @endforeach</p>
    @endif
    @if ($byPassword)
    <form method="post" action="/signIn/reauthentication/{{ $reauthentication->public_id }}/password">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="reauthentication-password">Your password</label>
            <input id="reauthentication-password" name="password" type="password" autocomplete="current-password" required>
        </p>
        <p><button type="submit">Confirm</button></p>
    </form>
    @endif
    <form method="post" action="/signIn/reauthentication/{{ $reauthentication->public_id }}/link">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p><button type="submit">{{ $byPassword ? 'Send me a link instead' : 'Email me a link' }}</button></p>
    </form>
@endsection
