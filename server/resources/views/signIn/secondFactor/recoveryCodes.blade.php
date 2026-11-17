{{--
    New recovery codes (docs/design.md SEC-2): shown on this page once, and kept only as fingerprints.
    Done leads back to the client that sent the person to give their second factor again (R127), or on
    to where a first set-up was begun from, such as the authorization address; otherwise to the factors
    page.
--}}
@extends('signIn.layout')

@section('title', 'Your recovery codes')

@section('content')
    @if ($codes !== [])
        <p>Keep these codes somewhere safe, apart from your phone or key: each one signs you in once if you lose your second factor. They are shown only now.</p>
        <ul data-testid="recovery-codes">
            @foreach ($codes as $code)
                <li><code>{{ $code }}</code></li>
            @endforeach
        </ul>
    @else
        <p>Recovery codes are shown once, when they are generated. To get new ones, generate a new set.</p>
    @endif
    <p><a href="{{ $done }}">Done</a></p>
@endsection
