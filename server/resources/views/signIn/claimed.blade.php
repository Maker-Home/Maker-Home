{{--
    The page a claim ends on (docs/design.md MIG-4, W-72): the sign-in is set, and it links to the portal,
    where the person confirms their details and signs any agreement not on file.
--}}
@extends('signIn.layout')

@section('title', 'Your sign-in is set')

@section('content')
    <p data-testid="claimed">Your sign-in is set, and your record is yours. Next, check your details and sign any agreement you have not signed here yet.</p>
    @if ($portal !== null)
        <p><a href="{{ $portal }}">Go to the member portal</a></p>
    @else
        <p><a href="/signIn/security">See how you sign in</a></p>
    @endif
@endsection
