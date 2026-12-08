{{--
    The account menu, under the person's round mark in the header: who they are, their own pages,
    Preferences, their sign-in and security, and signing out, and no control of its own (docs/design.md
    section 5.4, SEC-2, POR-16). It is the kit's dropdown button
    (<x-dropdown>), whose button is the mark, so it opens with script off; assets/menu.js closes it on
    Escape or a press elsewhere. A class given is added to its button's own, and `open` draws it open.

    `name` and `email` are the person as readPerson answers them; a page that reads nothing from the API
    gives neither, and the menu then says "Signed in". `photo` is given where the read of who is
    calling gives the address of the person's picture (App\Services\Admin\CurrentPerson::photo()): the mark
    then draws their picture from the frontend's address for pictures (App\Support\Kit\PictureAddress),
    with empty alt text since the name stands beside it, and otherwise their initials, or the icon of a
    person where the name gives none. The slot holds the person's own entries, each an
    <x-menu.entry> (Profile, and the entries the member's menu places here). Preferences follows them, the
    person's own choices about this site (App\Http\Controllers\Preferences\ShowPreferences), a link that
    opens in the modal (data-mh-modal) and with script off is a page of its own; it names the part of the page
    under it that a choice made there changes, the development bar at its foot (#devBar), which is drawn again
    when the modal closes. Sign-in and security is
    always there, as the one way to those pages, and signing out is the form with the forgery token, marked so
    what the portal keeps on the device is forgotten (assets/signOut.js). The offline page draws no
    account menu.

    Past Sign-in and security stands the Developer group, the kit's group of a menu (<x-menu.group>, a
    <details> element), closed until it is pressed: drawn open, so it is open with script off, and closed as the page loads (assets/menu.js,
    data-mh-closes-on-load), never opened on its own. It holds the admin menu's Developer entries that name
    no operation, from the one definition of the group (App\Support\Admin\AdminMenu::entriesForEveryoneIn()):
    API documentation, Personal access tokens, and Components where the site serves that page. So it asks the
    API nothing, and API keys, Apps and Webhooks, which a permission offers, are the admin menu's alone
    (docs/design.md section 5.4). `testid` is the menu's test id, another only for a sample on the component page.
--}}
@props(['name' => null, 'email' => null, 'photo' => null, 'open' => false, 'testid' => 'accountMenu'])
@inject('developerMenu', 'App\Support\Admin\AdminMenu')
@php
    $developer = $developerMenu->entriesForEveryoneIn(\App\Support\Admin\AdminMenuGroup::Developer);
    $initials = \App\Support\Kit\AccountMark::initials($name);
    $shownName = $name !== null && trim($name) !== '' ? $name : null;
@endphp
<x-dropdown label="Your account" align="end" :testid="$testid" :open="$open" {{ $attributes->class(['mh-account__toggle']) }}>
    <x-slot:toggle>
        <span class="mh-account__mark" aria-hidden="true">
            @if ($photo !== null)
                <img class="mh-account__photo" src="{{ $photo }}" alt="" width="34" height="34" data-testid="accountPhoto">
            @elseif ($initials !== '')
                {{ $initials }}
            @else
                <x-icon name="user" />
            @endif
        </span>
        <span class="mh-account__name">{{ $shownName ?? 'Signed in' }}</span>
        <x-icon name="chevron-down" />
    </x-slot:toggle>
    <div class="mh-account">
        <div class="mh-account__who" data-testid="signedIn">
            @if ($shownName !== null)
                <span class="mh-account__who-name">{{ $shownName }}</span>
                @if ($email !== null && $email !== '')
                    <span class="mh-account__who-email">{{ $email }}</span>
                @endif
            @else
                <span class="mh-account__who-name">Signed in</span>
            @endif
        </div>
        <div class="mh-account__entries">
            {{ $slot }}
            <a class="nav-link" href="{{ route('portal.preferences') }}" data-mh-modal data-mh-target="devBar" data-testid="preferencesEntry"><span class="nav-link-title">Preferences</span></a>
            <a class="nav-link" href="{{ route('signIn.security') }}" data-testid="signInAndSecurity"><span class="nav-link-title">Sign-in and security</span></a>
        </div>
        @if ($developer !== [])
            <x-menu.group label="Developer" :open="true" class="mh-account__group" data-mh-closes-on-load data-testid="accountDeveloper">
                @foreach ($developer as $entry)
                    <x-menu.entry :href="route($entry->routeName).($entry->fragment !== null ? '#'.$entry->fragment : '')" :label="$entry->label" :current="request()->routeIs($entry->routeName)" />
                @endforeach
            </x-menu.group>
        @endif
        <form method="post" action="{{ route('signOut') }}" class="mh-account__out" data-mh-sign-out>
            @csrf
            <x-button icon="logout" class="w-100">Sign out</x-button>
        </form>
    </div>
</x-dropdown>
