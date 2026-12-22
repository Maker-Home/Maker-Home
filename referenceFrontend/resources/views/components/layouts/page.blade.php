{{--
    The page shell every area shares: the kit's stylesheet and script, the frontend's own stylesheet,
    the site's icon (the organization's logo where it has one, else the portal's own,
    assets/portal/icon.svg, so no browser asks for a /favicon.ico that is not there), a skip link, the header, the page, and the footer with the link to the source
    (POR-17).
    The head names the icon iOS puts on the home screen, since it reads no icon of the manifest (POR-2):
    the 180 made from the organization's logo where it has one (routes/web/organizationLogos.php), else
    the portal's own 192. It names the colour of the browser's bars twice, the kit's light surface for a
    browser in light mode and its dark surface for one in dark mode (App\Support\Portal\PortalShell),
    before the theme's script, which sets both to the theme the person chose where they chose Light or
    Dark, so an installed portal's status bar follows the choice; for Auto it leaves them to the browser.
    Every page shows the theme the signed-in person chose, Light, Dark or Auto, dark where they have chosen
    none, and light for nobody signed in (App\Services\Theme\ThemeChoice, read from its cookie, asking
    the API nothing but on the first page after a sign-in): the kit's theme on the root element
    (data-bs-theme), and the choice beside it (data-mh-theme). Auto is drawn dark, and the theme's script
    (assets/theme.js), which loads first and is not deferred, sets the browser's own before the page is
    painted and follows it as it changes; it also sends the theme's control in place (<x-feature::preferences.theme-choice>),
    which Preferences holds.
    At the end of every page stands one empty sign-out form (SignOut::FORM_ID), outside every other form,
    which a refusal's Sign in again and Sign out send by their `form` attribute (<x-refusal>), so a refusal
    drawn inside a page's form holds no form of its own. The page the portal's service worker keeps to show
    with no network (`kept`: the badge page) draws none, so it carries no forgery secret; no refusal is
    drawn on it.
    Every page loads the scripts every page shares: every POST form is sent once (assets/sendOnce.js), a
    form marked data-mh-sign-out forgets what the portal keeps on the device (assets/signOut.js), an
    open menu list closes on Escape or a press elsewhere (assets/menu.js), and a form's page opened by a
    link marked data-mh-modal, or an "are you sure" box, is shown in the one modal the shell draws, an
    empty <dialog data-mh-modal> at the end of the page (assets/modal.js, <x-modal-page>,
    <x-confirm-action>), a list of rows adds and removes its rows in place (assets/repeater.js,
    <x-repeater>), a picture field makes a picture chosen smaller before it is sent and offers Take a picture
    where the browser has a camera (assets/camera.js, <x-field type="file" :picture=...>), a press whose form names parts of the page acts in place (assets/parts.js),
    saying what was done in the one place for notices the shell draws beside the dialog, an empty
    <div data-mh-notices>, the live region (role="status") a screen reader hears as it changes, and a
    search that offers rows to pick from offers them as a person types (assets/combobox.js,
    <x-combobox>), a row of chips kept to one line shows what fits and keeps the rest behind More
    (assets/chips.js, <x-chips one-row>), a popover opens from what it belongs to (assets/popover.js,
    <x-popover>), and a search over what a page shows keeps what matches as a person types
    (assets/filterBox.js, <x-filter-box>). At the right
    edge of every page, above the Feedback button and the development bar, stands a small Back to the top
    button, drawn hidden and shown once the page is scrolled down about a screen (assets/upButton.js). It is
    drawn at the end of the page's main region, so it stands in a landmark as everything shown does, and
    not on a device's own page, where nothing a touch could follow is drawn. Above the top edge of every
    page but a device's own stands the pull to refresh indicator, drawn hidden, which comes down as a
    finger pulls the page down from its top and loads the page again when the pull is let go
    (assets/refresh.js, POR-2); it is outside the main region, since it is decoration a screen reader
    never hears.

    The page's notice (<x-notices>) is written once, before the page's own content and so before its
    head, and before the lead where there is one: the sentence a write flashed for what it did, and a
    refusal that names no form. It is drawn here after the page it holds, so where the page's box drew it
    already (<x-modal-page>, a page that stays in the modal) the shell draws none. assets/parts.js says it
    in the place for notices; with script off it is a line before the page's h1. An answer whose policy allows a
    check's host (App\Services\Checkout\ChallengePages) loads the kit's widget mechanism
    (assets/widgets.js) and the check's own script (assets/challenge.js), which draw the check on the page
    and in the dialog, and marks the body data-mh-widgets, so assets/modal.js knows this page can draw a
    widget in the dialog. Each file's address carries its
    modification time, so a changed file is fetched again. No inline script and no style attribute
    (SEC-18). An area adds to the head with the `head` slot (a manifest link) and its own script files
    with the `scripts` slot, each a file of the frontend's own origin. The title ends with `siteName`:
    the organization's name from its setting (OPS-9), which a layout may pass and which is otherwise read
    here through App\Services\Admin\OrganizationTime, once a request; the system's own name is shown
    only where that cannot be read, a call that fails as a bug would being reported and the page still
    drawn, so an error page can use the shell, or where a page passes it because it must ask the API
    nothing.

    The header is one bar, the same in every area: on a phone the menu button, then the brand, which is
    the mark and `siteName` and leads to `home`. The organization's logo stands in place of the mark,
    before the name, where one is set and `siteName` is the organization's own name as this request
    already read it (OrganizationTime::logo(), so the logo costs no call of its own; drawn from its
    public address, routes/web/organizationLogos.php). The name beside it says whose it is, so the logo
    has an empty text alternative. The name is written in the brand's font (public/assets/app.css,
    .mh-header__name). The brand is a part of every page (siteBrand), so a
    press that changes the logo redraws it in place; then the area's menu (`menu`, an <x-menu>) along the top, or for the
    admin area down the side; then, on the right, `actions` (the switch and the account menu, or "Sign
    in"). On a phone the menu is a sheet under the header, opened by a link to its id, so it works with
    script off. `area` is the page's area (App\Enums\PageArea), which places the menu and says where a full
    page stops growing.

    `width` is the page's one word for its width (App\Enums\PageWidth): `full`, the default, for a page
    that shows many things, or `reading` for a page that is read or filled in. The page never writes a
    measurement; the stylesheet holds them.

    `<body>` carries data-mh-layout, which names the page's layout as the server draws it: its area, its
    width, the kit's own shell where the page is drawn in it, and the body's classes as given. No script
    changes it, so a tab's page (public/assets/parts.js) is known to be drawn in the same layout as this
    one by it, whatever a script added to the body since.

    `canonical` is the page's own absolute address and `description` a sentence for search results
    (docs/design.md POR-24): a public page gives both, and the head carries them as the canonical link and
    the description. A page that gives no canonical, which is every page of the sign-in, the portal, the
    admin screens and every page that acts on a link from a message, carries `noindex`, so no search engine
    lists it. An area adds a session's Event markup, one JSON-LD block, with the `head` slot.

    `heading`, a slot, is a layout's own title, drawn in the header after the brand: the reference's
    Frontend components (<x-layouts.reference>).

    `search`, a slot, is the area's search box (<x-search-box>), drawn in the header after the brand and
    the menu along the top, before the space. `searchBar`, a slot, is the magnifier that stands for it
    below 77.5rem and opens the same search in a bar under the header (<x-search-bar>),
    drawn apart from it, before `actions`.

    `lead`, a slot, is what leads the page, such as the headline block (<x-hero>): it is drawn first in
    the main region, flush under the header at the full width, and the page's own block follows it. A
    page with no lead is drawn as it always was.

    A layout that still draws its own navigation passes it as `navigation`, and the page is then drawn
    in the kit's own shell around it, with no header of this one's.

    Where an action or the page itself asked the person to confirm it is them, the dialog is drawn open
    at the top of the page (docs/design.md SEC-59, App\Services\Admin\Reauthentications::dialogFor()), with
    the dialog's script and, where a passkey is a way, the passkey's script. The page under it is drawn
    as it always is, so with script off the dialog is a box above it.

    `kiosk` marks a page shown on a screen that people walk past and may touch, such as the hardware's
    own page (docs/design.md HW-13): it draws nothing a touch could follow, so the brand is the logo and the
    name, as on any page, with no link, and the footer with the link to the source is left out. Its head's
    title is drawn larger, to be read from a step away (.mh-shell--kiosk). A page
    that read the organization with the hardware's own client passes its logo as `organizationLogo`.

    For a signed-in person who has it on, the foot of the page is the development bar (<x-feature::shell.dev-bar>, D236,
    R571), with its own stylesheet and script: a choice of Preferences, on from the start on a development
    site and off on any other (App\Services\DevBar\DevBarChoice, read from its cookie as the theme is).
    Where it is off neither is drawn nor loaded. For anyone signed in the bar stands in a part of its own,
    #devBar, empty where it is off, so that the choice of Preferences draws the bar or takes it away in
    place: turned on, it is drawn as its plain list until the next page loads its stylesheet and script.
    For nobody signed in, and on a kiosk page, there is no such part.
--}}
@props(['title', 'navigation' => null, 'bodyClass' => '', 'head' => null, 'scripts' => null, 'siteName' => null, 'area' => 'public', 'width' => 'full', 'home' => null, 'heading' => null, 'menu' => null, 'actions' => null, 'lead' => null, 'search' => null, 'searchBar' => null, 'kiosk' => false, 'kept' => false, 'organizationLogo' => null, 'canonical' => null, 'description' => null])
@php
    if ($siteName === null) {
        try {
            $siteName = app(\App\Services\Admin\OrganizationTime::class)->name();
        } catch (\RuntimeException $failure) {
            report($failure);
            $siteName = \App\Services\Admin\OrganizationTime::NO_NAME;
        }
    }
    $pageArea = \App\Enums\PageArea::from($area);
    $pageWidth = \App\Enums\PageWidth::from($width);
    $theme = app(\App\Services\Theme\ThemeChoice::class)->shown();
    $assets = ['assets/theme.js', 'assets/vendor/tabler/tabler.min.css', 'assets/app.css', 'assets/vendor/tabler/tabler.min.js', 'assets/sendOnce.js', 'assets/signOut.js', 'assets/menu.js', 'assets/modal.js', 'assets/parts.js', 'assets/combobox.js', 'assets/repeater.js', 'assets/camera.js', 'assets/upButton.js', 'assets/refresh.js', 'assets/chips.js', 'assets/popover.js', 'assets/filterBox.js', 'assets/portal/icon.svg', \App\Support\Portal\PortalShell::ICONS['192x192']];
    $versioned = [];
    foreach ($assets as $asset) {
        $versioned[$asset] = '/'.$asset.'?v='.(int) filemtime(public_path($asset));
    }
    $confirmDialog = request()->hasSession() ? app(\App\Services\Admin\Reauthentications::class)->dialogFor(request()->getPathInfo()) : null;
    $dialogScripts = [];
    if ($confirmDialog !== null) {
        $dialogScripts[] = 'assets/confirm.js';
        if ($confirmDialog->passkeyOptions !== null) {
            $dialogScripts[] = 'assets/passkey.js';
        }
    }
    $widgetScripts = request()->attributes->get(\App\Services\Checkout\ChallengePages::ATTRIBUTE) !== null ? ['assets/widgets.js', 'assets/challenge.js'] : [];
    $devBarOffered = ! $kiosk && app(\App\Services\DevBar\DevBarChoice::class)->offered();
    $devBar = $devBarOffered && app(\App\Services\DevBar\DevBarChoice::class)->shown();
    $devAssets = [];
    if ($devBar) {
        foreach (['assets/devBar.css', 'assets/devBar.js'] as $asset) {
            $devAssets[$asset] = '/'.$asset.'?v='.(int) filemtime(public_path($asset));
        }
    }
    $logo = $organizationLogo;
    if ($logo === null && $siteName !== \App\Services\Admin\OrganizationTime::NO_NAME) {
        $logo = app(\App\Services\Admin\OrganizationTime::class)->logo($siteName);
    }
    $hasMenu = $menu !== null && trim((string) $menu) !== '';
    $hasLead = $lead !== null && trim((string) $lead) !== '';
    $notices = new \Illuminate\Support\HtmlString(trim(\Illuminate\Support\Facades\Blade::render('<x-notices />')));
    $hasNotices = (string) $notices !== '';
@endphp
<!doctype html>
<html lang="en" data-bs-theme="{{ $theme->drawn() }}" data-mh-theme="{{ $theme->value }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ $siteName }}</title>
    @if ($canonical !== null)
        <link rel="canonical" href="{{ $canonical }}">
        @if ($description !== null && $description !== '')
            <meta name="description" content="{{ $description }}">
        @endif
    @else
        <meta name="robots" content="noindex">
    @endif
    <meta name="theme-color" media="(prefers-color-scheme: light)" content="{{ \App\Support\Portal\PortalShell::LIGHT_SURFACE }}">
    <meta name="theme-color" media="(prefers-color-scheme: dark)" content="{{ \App\Support\Portal\PortalShell::DARK_SURFACE }}">
    <script src="{{ $versioned['assets/theme.js'] }}"></script>
    @if ($logo !== null)
        <link rel="icon" href="{{ route('organization.logo', ['organizationLogoId' => $logo->id]) }}">
        <link rel="apple-touch-icon" href="{{ route('organization.logo.icon', ['organizationLogoId' => $logo->id, 'size' => \App\Enums\PortalIconSize::Touch->value]) }}">
    @else
        <link rel="icon" href="{{ $versioned['assets/portal/icon.svg'] }}" type="image/svg+xml">
        <link rel="apple-touch-icon" href="{{ $versioned[\App\Support\Portal\PortalShell::ICONS['192x192']] }}">
    @endif
    <link rel="stylesheet" href="{{ $versioned['assets/vendor/tabler/tabler.min.css'] }}">
    <link rel="stylesheet" href="{{ $versioned['assets/app.css'] }}">
    <script src="{{ $versioned['assets/vendor/tabler/tabler.min.js'] }}" defer></script>
    <script src="{{ $versioned['assets/sendOnce.js'] }}" defer></script>
    <script src="{{ $versioned['assets/signOut.js'] }}" defer></script>
    <script src="{{ $versioned['assets/menu.js'] }}" defer></script>
    <script src="{{ $versioned['assets/modal.js'] }}" defer></script>
    <script src="{{ $versioned['assets/parts.js'] }}" defer></script>
    <script src="{{ $versioned['assets/combobox.js'] }}" defer></script>
    <script src="{{ $versioned['assets/repeater.js'] }}" defer></script>
    <script src="{{ $versioned['assets/camera.js'] }}" defer></script>
    <script src="{{ $versioned['assets/upButton.js'] }}" defer></script>
    <script src="{{ $versioned['assets/refresh.js'] }}" defer></script>
    <script src="{{ $versioned['assets/chips.js'] }}" defer></script>
    <script src="{{ $versioned['assets/popover.js'] }}" defer></script>
    <script src="{{ $versioned['assets/filterBox.js'] }}" defer></script>
    @if ($devBar)
        <link rel="stylesheet" href="{{ $devAssets['assets/devBar.css'] }}">
        <script src="{{ $devAssets['assets/devBar.js'] }}" defer></script>
    @endif
    {{ $head }}
    {{ $scripts }}
    @foreach ($widgetScripts as $script)
        <script src="/{{ $script }}?v={{ (int) filemtime(public_path($script)) }}" defer></script>
    @endforeach
    @foreach ($dialogScripts as $script)
        <script src="/{{ $script }}?v={{ (int) filemtime(public_path($script)) }}" defer></script>
    @endforeach
</head>
<body class="{{ trim($bodyClass.' '.$pageArea->bodyClass()) }}" data-mh-layout="{{ trim($pageArea->value.' '.$pageWidth->value.($navigation !== null ? ' shell' : '').' '.$bodyClass) }}"@if ($widgetScripts !== []) data-mh-widgets @endif>
    <a class="visually-hidden-focusable mh-skip-link" href="#main">Skip to main content</a>
    @if ($navigation !== null)
        <div class="page">
            {{ $navigation }}
            <div class="page-wrapper">
                <main id="main" class="page-body" tabindex="-1">
                    @if ($confirmDialog !== null)
                        <x-confirm-dialog :dialog="$confirmDialog" />
                    @endif
                    @if ($hasLead && $hasNotices)
                        <div class="{{ $pageWidth->classes() }}">{{ $notices }}</div>
                    @endif
                    @if ($hasLead)
                        {{ $lead }}
                    @endif
                    <div class="{{ $pageWidth->classes() }}">
                        @unless ($hasLead)
                            {{ $notices }}
                        @endunless
                        {{ $slot }}
                    </div>
                    <x-button href="#" icon="arrow-up" of="Back to the top" title="Back to the top" class="mh-up" data-mh-up hidden testid="upButton"></x-button>
                </main>
                <x-feature::shell.source-footer />
            </div>
        </div>
    @else
        <div @class(['mh-shell', 'mh-shell--kiosk' => $kiosk])>
            <header class="mh-header">
                @if ($hasMenu)
                    <a class="mh-menu-button" href="#menu" aria-label="Show the menu"><x-icon name="menu-2" /></a>
                    <a class="mh-menu-button mh-menu-button--close" href="#" aria-label="Hide the menu"><x-icon name="x" /></a>
                @endif
                @if ($kiosk)
                    <span class="mh-header__brand" data-testid="organizationName">@if ($logo !== null)<img class="mh-header__logo" src="{{ route('organization.logo', ['organizationLogoId' => $logo->id]) }}" alt="" width="{{ $logo->width }}" height="{{ $logo->height }}" data-testid="organizationLogo">@else<span class="mh-header__mark" aria-hidden="true"></span>@endif<span class="mh-header__name">{{ $siteName }}</span></span>
                @else
                    <a class="mh-header__brand" href="{{ $home ?? '/' }}" id="siteBrand" data-mh-part data-testid="organizationName">@if ($logo !== null)<img class="mh-header__logo" src="{{ route('organization.logo', ['organizationLogoId' => $logo->id]) }}" alt="" width="{{ $logo->width }}" height="{{ $logo->height }}" data-testid="organizationLogo">@else<span class="mh-header__mark" aria-hidden="true"></span>@endif<span class="mh-header__name">{{ $siteName }}</span></a>
                @endif
                @if ($heading !== null)
                    {{ $heading }}
                @endif
                @if ($hasMenu && ! $pageArea->menuDownTheSide())
                    {{ $menu }}
                @endif
                @if ($search !== null)
                    {{ $search }}
                @endif
                <span class="mh-header__space"></span>
                @if ($searchBar !== null)
                    {{ $searchBar }}
                @endif
                @if ($actions !== null)
                    <div class="mh-header__actions">{{ $actions }}</div>
                @endif
            </header>
            <div class="mh-shell__body">
                @if ($hasMenu && $pageArea->menuDownTheSide())
                    {{ $menu }}
                @endif
                <div class="mh-shell__main">
                    <main id="main" @class(['mh-main', 'mh-main--lead' => $hasLead]) tabindex="-1">
                        @if ($confirmDialog !== null)
                            <x-confirm-dialog :dialog="$confirmDialog" />
                        @endif
                        @if ($hasLead && $hasNotices)
                            <div class="{{ $pageWidth->classes() }}">{{ $notices }}</div>
                        @endif
                        @if ($hasLead)
                            {{ $lead }}
                        @endif
                        <div class="{{ $pageWidth->classes() }}">
                            @unless ($hasLead)
                                {{ $notices }}
                            @endunless
                            {{ $slot }}
                        </div>
                        @unless ($kiosk)
                            <x-button href="#" icon="arrow-up" of="Back to the top" title="Back to the top" class="mh-up" data-mh-up hidden testid="upButton"></x-button>
                        @endunless
                    </main>
                    @unless ($kiosk)
                        <x-feature::shell.source-footer />
                    @endunless
                </div>
            </div>
        </div>
    @endif
    <x-feature::shell.feedback-widget :kiosk="$kiosk" />
    @unless ($kiosk)
        <div class="mh-refresh" data-mh-refresh hidden aria-hidden="true" data-testid="pullToRefresh"><x-icon name="refresh" /></div>
    @endunless
    @unless ($kept)
        <form id="{{ \App\Http\Controllers\SignIn\SignOut::FORM_ID }}" method="post" action="{{ route('signOut', [], false) }}" data-mh-sign-out hidden>@csrf</form>
    @endunless
    <div class="mh-notices" data-mh-notices role="status" aria-live="polite" data-testid="notices"></div>
    <dialog class="mh-modal" data-mh-modal data-testid="modalDialog"><div class="mh-modal__frame" data-mh-modal-content></div></dialog>
    @if ($devBarOffered)
        <div id="devBar" data-mh-part>
            @if ($devBar)
                <x-feature::shell.dev-bar />
            @endif
        </div>
    @endif
</body>
</html>
