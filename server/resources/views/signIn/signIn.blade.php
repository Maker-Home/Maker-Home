{{--
    The sign-in page (docs/design.md API-13, SEC-16, SEC-20): both ways are offered to every address
    alike, and a refusal never says which part was wrong.
--}}
@extends('signIn.layout')
@inject('sampleAdmin', \App\Support\SignInPages\SampleAdmin::class)

@section('title', 'Sign in')

@section('content')
    <section aria-labelledby="with-password">
        <h2 id="with-password">With your password</h2>
        <form method="post" action="/signIn/password">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
@if ($sampleAdmin->isOffered())
@foreach ($sampleAdmin->shortSignIns() as $shortName => $password)
            <p>On this development machine you can sign in as {{ $shortName }} with the password {{ $password }}.</p>
@endforeach
@endif
            <p>
                <label for="password-address">Email address</label>
                <input id="password-address" name="address" type="{{ $sampleAdmin->isOffered() ? 'text' : 'email' }}" autocomplete="username" required value="{{ old('address') }}">
            </p>
            <p>
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </p>
            <p><button type="submit">Sign in</button></p>
        </form>
        <p><a href="/signIn/reset">Forgot your password?</a></p>
    </section>
    <section aria-labelledby="with-link">
        <h2 id="with-link">With a link sent to your email</h2>
        <form method="post" action="/signIn/link">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <p>
                <label for="link-address">Email address</label>
                <input id="link-address" name="address" type="email" autocomplete="username" required>
            </p>
            <p><button type="submit">Send me a sign-in link</button></p>
        </form>
    </section>
@endsection
