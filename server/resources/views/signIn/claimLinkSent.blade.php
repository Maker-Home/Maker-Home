{{--
    What every request for a claim's link to an address of the person's own is told, whatever is on file
    (docs/design.md W-72, SEC-16).
--}}
@extends('signIn.layout')

@section('title', 'Check your email')

@section('content')
    <p data-testid="claim-link-sent">If a link can go to that address, it has been sent. Open it to set up your sign-in with that address. If none comes, ask an admin at the space.</p>
@endsection
