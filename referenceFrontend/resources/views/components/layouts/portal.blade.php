{{--
    The member portal's layout, made for a phone first (docs/design.md section 12, POR-1): one column, a
    top bar whose menu folds away below the desktop width, and the sign-out form, which carries the
    forgery secret; the menu ends with the way to the portal's security pages (SEC-2, POR-16). The brand is the
    organization's name as the API answers it (OPS-9), and the system's own on the offline page, which
    reads nothing from the API. The menu is $portalMenu, which the service providers feed (App\Support\Portal\PortalMenu),
    and the banners at the top of every page are the views later packages add (App\Support\Portal\PortalSlots);
    a page never edits this file to add itself.

    The head names the web manifest, so the portal installs (POR-2), and loads the portal's own script,
    which registers the service worker and keeps the person's name and standing for the offline page
    (POR-3, public/assets/portal/portal.js). `offline` draws the layout as the offline page shows it: every
    menu entry greyed out, since each needs the network, no banner and no sign-out form, so the page the
    worker keeps holds no forgery secret.
--}}
@props(['title', 'offline' => false, 'scripts' => null])
@inject('shell', 'App\Support\Portal\PortalShell')
@inject('slots', 'App\Support\Portal\PortalSlots')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php($siteName = $offline ? \App\Services\Admin\OrganizationTime::NO_NAME : $organization->name())
<x-layouts.page :title="$title" body-class="mh-portal" :site-name="$siteName">
    <x-slot:head>
        <link rel="manifest" href="{{ route('portal.shell.manifest', [], false) }}">
    </x-slot:head>
    <x-slot:scripts>
        <script src="{{ $shell->addressOf(\App\Support\Portal\PortalShell::SCRIPT) }}" data-service-worker="{{ $shell->workerAddress(route('portal.shell.worker', [], false)) }}" data-worker-scope="/portal" data-update-browser="{{ route('portal.shell.updateBrowser', [], false) }}" defer></script>
        {{ $scripts }}
    </x-slot:scripts>
    <x-slot:navigation>
        <header class="navbar navbar-expand-lg d-print-none" data-testid="portalNavigation">
            <div class="container-xl">
                <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#portalMenu"
                        aria-controls="portalMenu" aria-expanded="false" aria-label="Show the menu">
                    <span class="navbar-toggler-icon"></span>
                </button>
                <a class="navbar-brand pe-0 pe-lg-3" href="{{ route('portal.home') }}" data-testid="organizationName">{{ $siteName }}</a>
                @unless ($offline)
                    <div class="navbar-nav flex-row order-lg-last">
                        <form method="post" action="{{ route('signOut') }}" data-mh-sign-out>
                            @csrf
                            <button type="submit" class="btn btn-outline-secondary">
                                <x-icon name="logout" />
                                Sign out
                            </button>
                        </form>
                    </div>
                @endunless
                <div class="collapse navbar-collapse" id="portalMenu">
                    <ul class="navbar-nav">
                        @foreach ($portalMenu as $entry)
                            @if ($offline)
                                <li class="nav-item">
                                    <span class="nav-link disabled" aria-disabled="true"><span class="nav-link-title">{{ $entry->label }}</span></span>
                                </li>
                            @else
                                <li @class(['nav-item', 'active' => request()->routeIs(...$entry->marksRoutes())])>
                                    <a class="nav-link" href="{{ route($entry->routeName) }}" @if (request()->routeIs(...$entry->marksRoutes())) aria-current="page" @endif>
                                        <span class="nav-link-title">{{ $entry->label }}</span>
                                    </a>
                                </li>
                            @endif
                        @endforeach
                        @unless ($offline)
                            <li class="nav-item">
                                <a class="nav-link" href="{{ route('signIn.security', ['returnTo' => request()->getRequestUri()]) }}" data-testid="signInAndSecurity">
                                    <span class="nav-link-title">Sign-in and security</span>
                                </a>
                            </li>
                        @endunless
                    </ul>
                </div>
            </div>
        </header>
    </x-slot:navigation>
    @unless ($offline)
        @foreach ($slots->banners() as $banner)
            @include($banner)
        @endforeach
    @endunless
    {{ $slot }}
</x-layouts.page>
