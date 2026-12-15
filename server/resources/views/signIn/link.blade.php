{{--
    The page that asks for a sign-in link (docs/design.md SEC-16, SEC-20), the sign-in page's other way:
    the address, and Send me a sign-in link. What it answers is the same whether or not the address is on
    file.
--}}
@extends('signIn.layout')

@section('title', 'Email me a sign-in link')

@section('content')
    <p>Give the address you sign in with, and a link that signs you in is sent to it.</p>
    <form method="post" action="/signIn/link">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="link-address">Email address</label>
            <input id="link-address" name="address" type="email" autocomplete="username" required value="{{ old('address') }}">
        </p>
        <p><button type="submit">Send me a sign-in link</button></p>
    </form>
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
