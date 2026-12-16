{{--
    The public area's layout (docs/design.md section 5.4), in the kit's shell (x-layouts.page): the
    header with the brand, the public pages along the top (the home, whose calendar covers classes and
    sessions, the classes by program, which for a person signed in is their own Classes page, joining, and
    donating), and on the right the way in for a visitor or,
    for a person signed in, the account menu with their home, Preferences, their sign-in and security
    (SEC-2, POR-16), the Developer group and the way out. On a phone the menu button opens the pages as a sheet under the header, with script
    off too.

    It reads nothing from the API but the organization's name, which the page shell reads where a page
    does not pass it as `siteName` (OPS-9); where that cannot be read, the system's own is shown, so an
    error page can use it. The account menu says "Signed in" and no name, since
    no person is read here, and there is no switch to the admin pages, which only the API could offer.

    `width` is the page's word for its width (App\Enums\PageWidth). `signInReturnTo` is a path on the
    frontend that the page names as the one to come back to after signing in, such as the calendar's; the
    request's own address is never copied into the link. With none, a sign-in lands on the member's home
    (App\Services\SignIn\SignInFlow::HOME).

    `lead`, a slot, is passed on to the shell, which draws it flush under the header at the full width:
    the home pages' headline block (<x-hero>). Sign in, for a visitor, is the header's small button, after
    Sign in; a person signed in chooses the theme in Preferences, and a visitor's page is light.
    `head`, a slot, is passed on to the shell's head: a session's Open Graph tags and its Event markup.
    `canonical` and `description` are passed on to the shell, which writes the tags a search engine reads, or
    `noindex` where no canonical is given (docs/design.md POR-24).
--}}
@props(['title', 'scripts' => null, 'width' => 'full', 'siteName' => null, 'signInReturnTo' => null, 'lead' => null, 'head' => null, 'canonical' => null, 'description' => null])
@php
    $signedIn = app(\App\Services\SignIn\SignedInSession::class)->isSignedIn();
    $home = $signedIn ? route('portal.home') : route('public.home');
    $signInHref = $signInReturnTo !== null && \App\Support\LocalPath::is($signInReturnTo)
        ? route('signIn.start', ['returnTo' => $signInReturnTo])
        : route('signIn.start');
@endphp
<x-layouts.page :title="$title" :scripts="$scripts" area="public" :width="$width" :site-name="$siteName"
    :home="$home" :canonical="$canonical" :description="$description">
    @if ($head !== null)
        <x-slot:head>{{ $head }}</x-slot:head>
    @endif
    @if ($lead !== null)
        <x-slot:lead>{{ $lead }}</x-slot:lead>
    @endif
    <x-slot:menu>
        <x-menu variant="top" label="Pages" testid="publicNavigation">
            <x-menu.entry :href="$home" label="Home" :current="request()->routeIs('public.home', 'sessions.*')" />
            <x-menu.entry :href="$signedIn ? route('portal.classes') : route('public.classes')" label="Classes" :current="request()->routeIs('public.classes')" />
            <x-menu.entry :href="route('join')" label="Join" :current="request()->routeIs('join', 'join.*')" />
            <x-menu.entry :href="route('donate')" label="Donate" :current="request()->routeIs('donate', 'donate.*')" />
        </x-menu>
    </x-slot:menu>
    <x-slot:actions>
        @if ($signedIn)
            <x-feature::shell.account-menu>
                <x-menu.entry :href="route('portal.home')" label="Your home" />
                <x-menu.entry :href="route('portal.profile')" label="Profile" />
            </x-feature::shell.account-menu>
        @else
            <x-button variant="primary" :href="$signInHref" testid="signInLink">Sign in</x-button>
        @endif
    </x-slot:actions>
    {{ $slot }}
</x-layouts.page>
