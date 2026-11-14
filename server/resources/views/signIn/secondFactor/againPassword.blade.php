{{--
    The second factor given again by the sample admin of a developer's machine (docs/design.md R127,
    OPS-37), who has none: the password stands in for it, there and nowhere else, and brings the role's
    powers back as the sign-in did.
--}}
@extends('signIn.layout')

@section('title', 'Your password again')

@section('content')
    <p>Your role's powers have paused. On this developer's machine the sample admin gives the password to bring them back.</p>
    <form method="post" action="{{ $base }}/password">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="again-password">Password</label>
            <input id="again-password" name="password" type="password" autocomplete="current-password" required maxlength="1000">
        </p>
        <p><button type="submit">Go on</button></p>
    </form>
@endsection
