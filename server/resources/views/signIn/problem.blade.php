{{--
    Every refusal or failure on the sign-in pages, as a plain page (docs/design.md SEC-7, SEC-18): over a
    limit, a forged or stale form, a page that does not exist, anything unexpected.
--}}
@extends('signIn.layout')

@section('title', match (true) {
    $status === 429 => 'Please wait',
    $status === 419 => 'This form has gone stale',
    $status === 404 => 'Page not found',
    $status >= 500 => 'Something went wrong',
    default => 'That did not work',
})

@section('content')
    @if ($status === 429)
        <p data-testid="problem">Too many tries from here. Please wait{{ $retryAfter !== null ? ' '.$retryAfter.' seconds' : ' a little' }} and try again.</p>
    @elseif ($status === 419)
        <p data-testid="problem">The form was open too long, or did not come from this page. Go back, reload the page and try again.</p>
    @elseif ($status === 404)
        <p data-testid="problem">There is no page at this address.</p>
    @elseif ($status >= 500)
        <p data-testid="problem">Something went wrong on our side. Please try again in a moment.</p>
    @else
        <p data-testid="problem">That did not work. Go back and try again.</p>
    @endif
    <p><a href="/signIn">Back to sign in</a></p>
@endsection
