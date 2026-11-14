{{--
    The public face's layout: a top bar with the public pages and the way in, for anyone, on a phone and
    on a desktop (docs/design.md section 5.4), and for a signed-in person that they are, their portal and
    the way out, with the way to the portal's security pages (SEC-2, POR-16). It never needs a session and
    reads nothing from the API, so an error page can use it and a public page may be kept.
--}}
@props(['title', 'scripts' => null])
@php
    $signedIn = app(\App\Services\SignIn\SignedInSession::class)->isSignedIn();
@endphp
<x-layouts.page :title="$title" :scripts="$scripts">
    <x-slot:navigation>
        <header class="navbar navbar-expand-md d-print-none" data-testid="publicNavigation">
            <div class="container-xl">
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#publicMenu"
                        aria-controls="publicMenu" aria-expanded="false" aria-label="Show the menu">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <a class="navbar-brand pe-0 pe-md-3" href="{{ route('public.home') }}">MakerHome</a>
                <div class="navbar-nav flex-row order-md-last">
                    @if ($signedIn)
                        <span class="align-self-center me-2" data-testid="signedIn">Signed in</span>
                        <a class="btn btn-primary me-2" href="{{ route('portal.home') }}">Your portal</a>
                        <a class="btn btn-outline-secondary me-2" href="{{ route('signIn.security', ['returnTo' => request()->getRequestUri()]) }}" data-testid="signInAndSecurity">Sign-in and security</a>
                        <form method="post" action="{{ route('signOut') }}">
                            @csrf
                            <button type="submit" class="btn btn-outline-secondary">Sign out</button>
                        </form>
                    @else
                        <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => route('portal.home', [], false)]) }}">Sign in</a>
                    @endif
                </div>
                <div class="collapse navbar-collapse" id="publicMenu">
                    <ul class="navbar-nav">
                        <li @class(['nav-item', 'active' => request()->routeIs('public.home')])>
                            <a class="nav-link" href="{{ route('public.home') }}" @if (request()->routeIs('public.home')) aria-current="page" @endif>
                                <span class="nav-link-title">Home</span>
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </header>
    </x-slot:navigation>
    {{ $slot }}
</x-layouts.page>
