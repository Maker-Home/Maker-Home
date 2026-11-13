{{--
    The member portal's layout, made for a phone first (docs/design.md section 12, POR-1): one column, a
    top bar whose menu folds away below the desktop width, and the sign-out form, which carries the
    forgery secret.
--}}
@props(['title'])
<x-layouts.page :title="$title" body-class="mh-portal">
    <x-slot:navigation>
        <header class="navbar navbar-expand-lg d-print-none" data-testid="portalNavigation">
            <div class="container-xl">
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#portalMenu"
                        aria-controls="portalMenu" aria-expanded="false" aria-label="Show the menu">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <a class="navbar-brand pe-0 pe-lg-3" href="{{ route('portal.home') }}">MakerHome</a>
                <div class="navbar-nav flex-row order-lg-last">
                    <form method="post" action="{{ route('signOut') }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary">
                            <x-icon name="logout" />
                            Sign out
                        </button>
                    </form>
                </div>
                <div class="collapse navbar-collapse" id="portalMenu">
                    <ul class="navbar-nav">
                        <li @class(['nav-item', 'active' => request()->routeIs('portal.home')])>
                            <a class="nav-link" href="{{ route('portal.home') }}" @if (request()->routeIs('portal.home')) aria-current="page" @endif>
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
