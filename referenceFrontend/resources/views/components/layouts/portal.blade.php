{{--
    The member's layout, made for a phone first (docs/design.md section 12, POR-1), in the kit's shell
    (x-layouts.page, area `member`): one header with the menu button on a phone, the brand, the bar of the
    member's pages along the top, and on the right the switch to the admin pages and the account menu.

    The brand is the organization's name as the API answers it (OPS-9); it leads to the member's home. The menu is $portalMenu, which
    the service providers feed (App\Support\Portal\PortalMenu): the bar holds the entries placed along it
    and the bar's groups, each a <details> that opens with script off, and the account menu holds the
    entries placed under the person's name, then the one way to their sign-in and security, then the
    sign-out form, which carries the forgery secret (SEC-2, POR-16). A page never edits this file to add
    itself. An entry whose page asks a permission the person does not hold is drawn disabled, with the kit's
    sentence (App\Support\Portal\PortalMenuEntry::isDisabledFor()). On a phone the bar is a sheet under the header, opened by a link to its id.

    The switch between the member's pages and the admin pages is drawn only for a person the API says has
    anything in the admin area: the read of who is calling, `readCurrentToken`, holds a permission a role
    gives, beyond what the person's standing gives (App\Services\Admin\CurrentPerson, asked once a page
    and kept nowhere). A member with no role never sees it. The account menu's Developer group stands in every signed-in person's account menu, with API documentation, Plugin interfaces, Personal access tokens and Frontend components (docs/design.md section 5.4, ADM-20). It stands in the header on a wide screen and first
    in the menu's sheet on a phone. The account menu names the person, and shows their picture where they
    have one, as that same read answers them, and
    says "Signed in" where that read is refused, so the frame asks the API about the caller once (R580).

    The banners at the top of every page are the views later packages add (App\Support\Portal\PortalSlots).
    `width` is the page's one word for its width (App\Enums\PageWidth), `full` or `reading`. `lead`, a
    slot, is passed on to the shell, which draws it flush under the header at the full width: the member's
    home's headline block (<x-hero>). `head`, a slot, is added to the shell's head after the manifest: an
    session's Open Graph tags.

    The head names the web manifest, so the portal installs (POR-2), and loads the portal's own script,
    which registers the service worker (POR-3, public/assets/portal/portal.js).

    At the top of the content, above the banners and the page's header, every page draws the offer to add the portal to the home screen (POR-23), hidden: a sentence naming the
    organization, the two taps for Safari on an iPhone or iPad, and Install, Not now and Got it. Its script
    (public/assets/portal/install.js) shows it, with the parts that fit the browser, once on a phone and
    never in the installed portal. The badge screen's own line to add the site (POR-4) stands apart.

    The header holds the search box (<x-search-box>) and, where the box has no room, the magnifier that opens the same search in a bar under the header (<x-search-bar>), which sends its words to the member's results page,
    with assets/search.js, its key "/".

    On a phone the header holds the badge button (<x-feature::badge.badge-button>), first on the right, on every page.
    Every page loads the badge's script (public/assets/portal/badge.js) with the person's id and name, so a
    phone is enrolled quietly the first time the person opens the portal on it (ACC-26), and the QR code
    encoder, and draws the badge's dialog (<x-feature::badge.badge-dialog>), which the badge button and the home's badge
    tile open over the page.
--}}
@props(['title', 'scripts' => null, 'width' => 'full', 'lead' => null, 'head' => null])
@inject('shell', 'App\Support\Portal\PortalShell')
@inject('slots', 'App\Support\Portal\PortalSlots')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $bar = $portalMenu->barFor($portalPerson);
    $accountEntries = $portalMenu->accountFor($portalPerson);
    $caller = app(\App\Services\Admin\CurrentPerson::class);
    $hasAdminPages = $caller->hasRolePermission();
@endphp
<x-layouts.page :title="$title" area="member" :width="$width" body-class="mh-portal" :site-name="$organization->name()" :home="route('portal.home')">
    <x-slot:head>
        <link rel="manifest" href="{{ route('portal.shell.manifest', [], false) }}">
        {{ $head }}
    </x-slot:head>
    <x-slot:scripts>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::SCRIPT) }}" data-service-worker="{{ $shell->workerUrl(route('portal.shell.worker', [], false)) }}" data-worker-scope="/portal" data-update-browser="{{ route('portal.shell.updateBrowser', [], false) }}" defer></script>
        <script src="/assets/search.js?v={{ (int) filemtime(public_path('assets/search.js')) }}" defer></script>
        <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::INSTALL_SCRIPT) }}" defer></script>
        @if ($caller->id() !== null)
            <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::ENCODER) }}" defer></script>
            <script src="{{ $shell->urlOf(\App\Support\Portal\PortalShell::BADGE_SCRIPT) }}" data-mh-badge="portal" data-person-id="{{ $caller->id() }}" data-person-name="{{ $caller->name() }}" data-enroll-address="{{ route('portal.badge.enroll', [], false) }}" defer></script>
        @endif
        {{ $scripts }}
    </x-slot:scripts>
    <x-slot:search>
        <x-search-box :action="route('portal.search')" />
    </x-slot:search>
    <x-slot:searchBar>
        <x-search-bar :action="route('portal.search')" />
    </x-slot:searchBar>
    @if ($lead !== null)
        <x-slot:lead>{{ $lead }}</x-slot:lead>
    @endif
    <x-slot:menu>
        <x-menu label="Your pages" testid="portalNavigation">
            @if ($hasAdminPages)
                <x-slot:before>
                    <x-feature::shell.area-switch area="member" testid="areaSwitchInMenu" />
                </x-slot:before>
            @endif
            @foreach ($bar as $item)
                @if ($item instanceof \App\Support\Portal\PortalMenuGroup)
                    <x-menu.group :label="$item->heading()">
                        @foreach ($item->entries as $entry)
                            <x-menu.entry :label="$entry->label" :href="route($entry->routeName)" :current="request()->routeIs(...$entry->marksRoutes())" :no-permission="$entry->isDisabledFor($caller)" />
                        @endforeach
                    </x-menu.group>
                @else
                    <x-menu.entry :label="$item->label" :href="route($item->routeName)" :current="request()->routeIs(...$item->marksRoutes())" :no-permission="$item->isDisabledFor($caller)" />
                @endif
            @endforeach
        </x-menu>
    </x-slot:menu>
    <x-slot:actions>
        <x-feature::badge.badge-button :href="route('portal.badge', [], false)" />
        @if ($hasAdminPages)
            <x-feature::shell.area-switch area="member" />
        @endif
        <x-feature::shell.account-menu :name="$caller->name()" :email="$caller->signInAddress()" :photo="$caller->photo()">
            @foreach ($accountEntries as $entry)
                <x-menu.entry :label="$entry->label" :href="route($entry->routeName)" :current="request()->routeIs(...$entry->marksRoutes())" :no-permission="$entry->isDisabledFor($caller)" />
            @endforeach
        </x-feature::shell.account-menu>
    </x-slot:actions>
    <x-alert tone="info" role="status" data-mh-install hidden data-testid="installOffer">
        <p class="mb-2">Add {{ $organization->name() }} to your home screen for your badge and your membership in one tap.</p>
        <p class="mb-2" data-mh-install-steps hidden>Tap Share, then Add to Home Screen.</p>
        <div class="btn-list">
            <x-button variant="primary" type="button" data-mh-install-go hidden>Install</x-button>
            <x-button type="button" data-mh-install-later hidden>Not now</x-button>
            <x-button type="button" data-mh-install-ok hidden>Got it</x-button>
        </div>
    </x-alert>
    @foreach ($slots->banners() as $banner)
        @include($banner)
    @endforeach
    {{ $slot }}
    @if ($caller->id() !== null)
        <x-feature::badge.badge-dialog />
    @endif
</x-layouts.page>
