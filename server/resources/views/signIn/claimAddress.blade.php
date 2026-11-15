{{--
    The page that asks for an address of the person's own, where a claim's link cannot set up a sign-in
    with the address it was sent to (docs/design.md W-72, MEM-20, SEC-16). It never says why.
--}}
@extends('signIn.layout')

@section('title', 'Give an address of your own')

@section('content')
    <p data-testid="claim-address">This link cannot set up a sign-in with the address it was sent to. Give an email address of your own, one nobody else uses, and a new link goes to it.</p>
    <form method="post" action="/signIn/claimAddress">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        <p>
            <label for="claim-address-field">Email address</label>
            <input id="claim-address-field" name="address" type="email" autocomplete="email" required>
        </p>
        <p><button type="submit">Send me a link</button></p>
    </form>
    <p>If you have no address of your own, an admin can give you a sign-in at the space, after seeing a photo ID.</p>
@endsection
